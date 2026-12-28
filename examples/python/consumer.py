#!/usr/bin/env python3
"""A reference consumer for the sanction lists dataset.

It keeps a copy of the dataset in a directory of your choosing, current to the
version the publisher's signed latest.json names, by the steps SCHEMA.md gives
under "Consuming the dataset":

- the first run loads every list in full;
- later runs apply the versions published since, from their deltas, and check
  the result against the newest version's signed manifest;
- every file is checked against a manifest signed with a key you trust;
- anything that does not check out leaves the copy as it was, and a chain of
  deltas that cannot be followed is replaced by a full load;
- --to loads an earlier version, and a version the publisher withdrew is never
  loaded.

    pip install --require-hashes -r requirements.txt
    python consumer.py sync --store ./sanctions --trust KEY_ID:PUBLIC_KEY
    python consumer.py status --store ./sanctions

KEY_ID:PUBLIC_KEY is a row of the table under Signatures in README.md. Give
--trust once for each key you trust.

Your screening reads the copy through state.json: "directory" names the folder
that holds one data/<CODE>.ndjson per list, exactly as published.

Python 3.9 or later. Exit status: 0 done, 1 refused or not current (the copy is
as it was), 2 a mistake on the command line.
"""

import argparse
import base64
import datetime
import hashlib
import json
import os
import re
import shutil
import sys
import tempfile
import urllib.error
import urllib.request

from nacl.exceptions import BadSignatureError
from nacl.signing import VerifyKey

DEFAULT_SOURCE = "https://raw.githubusercontent.com/Prymera-Consulting-Private-Limited/sanction-lists"

# The record shape and the name normalisation this consumer was written for. A
# version published under any other number is refused (SCHEMA.md, Compatibility).
SCHEMA_VERSION = 1
NORMALIZATION_VERSION = 1

# The publisher sets out to read every list every night, so checked_at should
# never be much more than a day old. It moves only on a night that read them
# all, so a list held back for two days also makes this copy out of date; each
# list's own checked_at says which (see SCHEMA.md, "Freshness").
OUT_OF_DATE_AFTER_HOURS = 48

VERSION = re.compile(r"^\d{4}\.\d{2}\.\d{2}(\.\d+)?$")
MOMENT = re.compile(r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$")
MOMENT_FORMAT = "%Y-%m-%dT%H:%M:%SZ"
OPERATIONS = ("added", "changed", "removed")


class Refused(Exception):
    """Something did not check out, so the copy is left as it was.

    code is one of the codes under "When to refuse" in SCHEMA.md.
    """

    def __init__(self, code, message):
        super().__init__(message)
        self.code = code


class DoesNotApply(Exception):
    """The deltas cannot bring the copy held to the version wanted. A full load can."""


class Source:
    """The published dataset: files at a git ref, as raw.githubusercontent.com serves them."""

    def __init__(self, base_url, trusted_keys):
        self.base_url = base_url.rstrip("/")
        self.trusted_keys = trusted_keys

    def fetch(self, ref, path, missing_ok=False):
        try:
            with urllib.request.urlopen(f"{self.base_url}/{ref}/{path}", timeout=60) as response:
                return response.read()
        except urllib.error.HTTPError as error:
            if error.code == 404 and missing_ok:
                return None
            raise Refused("fetch_failed", f"{path} at {ref} could not be fetched: HTTP {error.code}.") from None
        except OSError as error:
            raise Refused("fetch_failed", f"{path} at {ref} could not be fetched: {error}.") from None

    def download(self, ref, path, target):
        """Streams one file to target and returns its sha256, for the caller to check."""
        digest = hashlib.sha256()
        try:
            with urllib.request.urlopen(f"{self.base_url}/{ref}/{path}", timeout=300) as response, open(target, "wb") as out:
                for chunk in iter(lambda: response.read(1 << 20), b""):
                    digest.update(chunk)
                    out.write(chunk)
        except urllib.error.HTTPError as error:
            raise Refused("fetch_failed", f"{path} at {ref} could not be fetched: HTTP {error.code}.") from None
        except OSError as error:
            raise Refused("fetch_failed", f"{path} at {ref} could not be fetched: {error}.") from None
        return digest.hexdigest()

    def verified(self, ref, path):
        """The file's bytes, once its signature has been checked against those very bytes."""
        data = self.fetch(ref, path)
        signature_file = self.fetch(ref, path + ".sig", missing_ok=True)
        # Only a signature that is not there counts as unsigned. Any other
        # failure to read one stops the run rather than skipping the check.
        if signature_file is None:
            raise Refused("not_signed", f"{path} at {ref} has no signature beside it.")
        try:
            signature = json.loads(signature_file)
            key_id, algorithm = signature["key_id"], signature["algorithm"]
            raw_signature = base64.b64decode(signature["signature"], validate=True)
        except (ValueError, KeyError, TypeError):
            raise Refused("bad_signature", f"{path}.sig at {ref} is not a signature.") from None
        if not isinstance(key_id, str) or not isinstance(algorithm, str):
            raise Refused("bad_signature", f"{path}.sig at {ref} is not a signature.")
        if algorithm != "ed25519":
            raise Refused("bad_signature", f"{path} at {ref} is signed with {algorithm}, not ed25519.")
        key = self.trusted_keys.get(key_id)
        if key is None:
            raise Refused("unknown_key", f"{path} at {ref} is signed with key {key_id}, which is not one you trust.")
        try:
            key.verify(data, raw_signature)
        except (BadSignatureError, ValueError):
            raise Refused("bad_signature", f"{path} at {ref} does not match its signature.") from None
        return data


class Store:
    """The copy kept on this machine.

    state.json says which version is held and in which directory. A new version
    is built in a directory of its own and state.json is replaced in one rename,
    so whatever reads the copy sees one version or the next, never a mix, and a
    run that stops part way leaves the version held as it was.
    """

    def __init__(self, path):
        self.path = path
        os.makedirs(path, exist_ok=True)

    def held(self):
        try:
            with open(os.path.join(self.path, "state.json"), encoding="utf-8") as file:
                return json.load(file)
        except FileNotFoundError:
            return None

    def list_file(self, state, code):
        return os.path.join(self.path, state["directory"], "data", f"{code}.ndjson")

    def new_directory(self):
        return tempfile.mkdtemp(prefix=".building-", dir=self.path)

    def install(self, building, manifest, manifest_sha256):
        """Makes the version built in building the one held, in one step."""
        previous = self.held()
        directory = f"{manifest['version']}-{os.path.basename(building)[len('.building-'):]}"
        os.rename(building, os.path.join(self.path, directory))
        state = {
            "version": manifest["version"],
            "directory": directory,
            "manifest_sha256": manifest_sha256,
            "schema_version": manifest["schema_version"],
            "normalization_version": manifest["normalization_version"],
            "lists": list(manifest["lists"]),
            "loaded_at": datetime.datetime.now(datetime.timezone.utc).strftime(MOMENT_FORMAT),
        }
        replace_file(os.path.join(self.path, "state.json"), json.dumps(state, indent=2).encode("utf-8") + b"\n")
        if previous is not None:
            shutil.rmtree(os.path.join(self.path, previous["directory"]), ignore_errors=True)

    def keep_latest(self, data):
        """The last latest.json verified, which status judges freshness from."""
        replace_file(os.path.join(self.path, "latest.json"), data)

    def remove_leftovers(self):
        """Directories a run left behind when it stopped part way."""
        held = self.held()
        for name in os.listdir(self.path):
            unfinished = name.startswith(".building-")
            replaced = re.match(r"^\d{4}\.\d{2}\.\d{2}(\.\d+)?-", name) is not None and (held is None or name != held["directory"])
            if unfinished or replaced:
                shutil.rmtree(os.path.join(self.path, name), ignore_errors=True)


def replace_file(path, data):
    """Writes data to path in one step: a reader sees the old file or the new one."""
    temporary = path + ".tmp"
    with open(temporary, "wb") as file:
        file.write(data)
        file.flush()
        os.fsync(file.fileno())
    os.replace(temporary, path)


def file_sha256(path):
    digest = hashlib.sha256()
    with open(path, "rb") as file:
        for chunk in iter(lambda: file.read(1 << 20), b""):
            digest.update(chunk)
    return digest.hexdigest()


def version_key(version):
    """Publishing order: 2026.11.01 before 2026.11.01.2 before 2026.11.02."""
    return tuple(int(part) for part in version.split("."))


def is_moment(value):
    if not isinstance(value, str) or MOMENT.match(value) is None:
        return False
    try:
        datetime.datetime.strptime(value, MOMENT_FORMAT)
    except ValueError:
        return False
    return True


def read_latest(data):
    """latest.json, and the versions the publisher has withdrawn (SCHEMA.md, Withdrawn versions)."""
    try:
        latest = json.loads(data)
    except ValueError:
        raise Refused("bad_latest", "latest.json is not JSON.") from None
    version = latest.get("version") if isinstance(latest, dict) else None
    if not isinstance(version, str) or VERSION.match(version) is None:
        raise Refused("bad_latest", "latest.json names no version.")
    withdrawn = latest.get("withdrawn", [])
    in_form = isinstance(withdrawn, list) and all(
        isinstance(entry, dict)
        and isinstance(entry.get("version"), str)
        and VERSION.match(entry["version"]) is not None
        and is_moment(entry.get("withdrawn_at"))
        and isinstance(entry.get("reason"), str)
        and entry["reason"] != ""
        for entry in withdrawn
    )
    if not in_form:
        raise Refused("bad_latest", "The withdrawn versions in latest.json are not in the published form.")
    withdrawn_versions = [entry["version"] for entry in withdrawn]
    if version in withdrawn_versions:
        raise Refused("bad_latest", f"latest.json points to {version} and also withdraws it.")
    return latest, withdrawn_versions


def delta_chain(source, held_version, target, withdrawn, target_manifest):
    """The deltas from the version held to the target, or why there are none.

    versions.json is not signed, so it only proposes the order. Each version's
    own signed manifest must name the version before it in the chain. Whatever
    stops the chain being proven means a full load, not a refusal: the version
    wanted is verified on its own, and a manifest between signed with a key
    since retired is the usual case.
    """
    try:
        versions = json.loads(source.fetch("main", "versions.json"))
        order = [entry["version"] for entry in versions if entry["version"] not in withdrawn]
    except Refused as refusal:
        return None, f"versions.json could not be fetched ({refusal.code})"
    except (ValueError, KeyError, TypeError):
        return None, "versions.json could not be read"
    if held_version not in order or target not in order or order.index(target) <= order.index(held_version):
        return None, f"{held_version} is not a version before {target} in versions.json"

    chain = []
    previous = held_version
    for version in order[order.index(held_version) + 1 : order.index(target) + 1]:
        if version == target:
            manifest = target_manifest
        else:
            try:
                manifest = json.loads(source.verified(f"v{version}", "data/manifest.json"))
            except Refused as refusal:
                return None, f"the manifest of {version} could not be verified ({refusal.code})"
            except ValueError:
                return None, f"the manifest of {version} is not JSON"
        if not isinstance(manifest, dict) or manifest.get("version") != version or manifest.get("previous_version") != previous:
            return None, f"the signed manifest of {version} does not follow {previous}"
        if manifest.get("delta") is None:
            return None, f"{version} was published without a delta"
        chain.append((version, manifest["delta"]))
        previous = version
    return chain, None


def canonical_line(entity):
    """An entry as a data file holds it (SCHEMA.md, Canonical form and hash).

    An entry in a delta is already in canonical form, so encoding it again
    without reordering anything gives the published bytes.
    """
    text = json.dumps(entity, ensure_ascii=False, separators=(",", ":"))
    return text.replace("\u2028", "\\u2028").replace("\u2029", "\\u2029")


def read_entries(path):
    """id -> (line, content_hash) for a list as held."""
    entries = {}
    try:
        with open(path, encoding="utf-8", newline="\n") as file:
            for line in file:
                line = line.rstrip("\n")
                entry = json.loads(line)
                entries[entry["id"]] = (line, entry["content_hash"])
    except (ValueError, KeyError, TypeError):
        raise DoesNotApply(f"the {os.path.basename(path)} held could not be read") from None
    return entries


def write_entries(path, entries):
    # Ordered by id compared byte by byte, as the publisher orders a data file.
    with open(path, "w", encoding="utf-8", newline="\n") as file:
        for entry_id in sorted(entries, key=lambda value: value.encode("utf-8")):
            file.write(entries[entry_id][0] + "\n")


def apply_operation(entries, operation):
    """One delta line, refused unless the copy held is what the line was worked out against."""
    entry_id, op = operation.get("id"), operation.get("op")
    if op not in OPERATIONS:
        raise DoesNotApply(f"a delta line for {entry_id} is not an added, changed or removed entry")
    entity = operation.get("entity")
    if op != "removed" and not (isinstance(entity, dict) and isinstance(entity.get("content_hash"), str)):
        raise DoesNotApply(f"the delta line for {entry_id} carries no entry")
    held = entries.get(entry_id)
    if op == "added" and held is not None:
        raise DoesNotApply(f"{entry_id} is added, and is already held")
    if op != "added" and (held is None or held[1] != operation.get("previous_content_hash")):
        raise DoesNotApply(f"{entry_id} is {op}, and is not held as the delta says it was")
    if op == "removed":
        del entries[entry_id]
    else:
        entries[entry_id] = (canonical_line(entity), entity["content_hash"])


def apply_deltas(source, store, held, chain, manifest, building):
    """Brings the lists held to manifest's version, then checks them against its signed manifest."""
    # Every delta is checked before any list is touched.
    operations = {}
    delta_file = os.path.join(building, "delta.ndjson")
    for version, delta in chain:
        if source.download(f"v{version}", delta["path"], delta_file) != delta["sha256"]:
            raise Refused("file_mismatch", f"{delta['path']} at v{version} does not match its signed manifest.")
        try:
            with open(delta_file, encoding="utf-8", newline="\n") as file:
                for line in file:
                    operation = json.loads(line)
                    operations.setdefault(operation.get("list"), []).append(operation)
        except (ValueError, AttributeError, TypeError):
            raise DoesNotApply(f"{delta['path']} at v{version} could not be read") from None
        os.remove(delta_file)

    os.makedirs(os.path.join(building, "data"))
    for code in manifest["lists"]:
        held_file = store.list_file(held, code)
        target = os.path.join(building, "data", f"{code}.ndjson")
        if code not in operations:
            # A list that left the dataset and came back within the chain lands
            # here or in apply_operation, and a full load replaces it.
            if not os.path.exists(held_file):
                raise DoesNotApply(f"{code} is not held, and no delta adds it")
            shutil.copyfile(held_file, target)
            continue
        entries = read_entries(held_file) if os.path.exists(held_file) else {}
        for operation in operations[code]:
            apply_operation(entries, operation)
        write_entries(target, entries)

    # The publisher checks before publishing that its deltas give its data
    # files byte for byte, so anything else means the copy held had drifted.
    for code in manifest["lists"]:
        path = f"data/{code}.ndjson"
        if file_sha256(os.path.join(building, path)) != manifest["files"].get(path):
            raise DoesNotApply(f"{path} does not match the manifest of {manifest['version']} once the deltas are applied")


def load_in_full(source, manifest, building):
    tag = f"v{manifest['version']}"
    os.makedirs(os.path.join(building, "data"), exist_ok=True)
    for code in manifest["lists"]:
        path = f"data/{code}.ndjson"
        if source.download(tag, path, os.path.join(building, path)) != manifest["files"].get(path):
            raise Refused("file_mismatch", f"{path} at {tag} does not match its signed manifest.")


def sync(args):
    source = Source(args.source, dict(args.trust))
    store = Store(args.store)
    store.remove_leftovers()
    held = store.held()

    latest_data = source.verified("main", "latest.json")
    latest, withdrawn = read_latest(latest_data)

    held_is_withdrawn = held is not None and held["version"] in withdrawn
    if args.to is not None:
        if args.to in withdrawn:
            raise Refused("withdrawn", f"{args.to} was withdrawn by the publisher, so it is never loaded.")
        target = args.to
    else:
        # Only a withdrawal moves the published version back. Anything else is
        # an old copy of latest.json being served again.
        if held is not None and not held_is_withdrawn and version_key(latest["version"]) < version_key(held["version"]):
            raise Refused("went_backwards", f"latest.json points to {latest['version']}, before the {held['version']} held, and withdraws nothing held.")
        target = latest["version"]

    if held is not None and held["version"] == target and not held_is_withdrawn and not args.full:
        store.keep_latest(latest_data)
        print(f"Already holding {target}. The publisher last checked the lists at {latest.get('checked_at', latest.get('generated_at'))}.")
        return 0

    tag = f"v{target}"
    manifest_data = source.verified(tag, "data/manifest.json")
    try:
        manifest = json.loads(manifest_data)
    except ValueError:
        manifest = None
    if not isinstance(manifest, dict):
        raise Refused("manifest_mismatch", f"The manifest at {tag} is not JSON.")
    manifest_sha256 = hashlib.sha256(manifest_data).hexdigest()
    # A correctly signed manifest of another version, served under this tag,
    # would otherwise load old data as if it were new.
    if manifest.get("version") != target:
        raise Refused("manifest_mismatch", f"The manifest at {tag} describes {manifest.get('version')}, not {target}.")
    if target == latest["version"] and manifest_sha256 != latest.get("manifest_sha256"):
        raise Refused("manifest_mismatch", f"The manifest at {tag} is not the one latest.json names.")
    if manifest.get("schema_version") != SCHEMA_VERSION or manifest.get("normalization_version") != NORMALIZATION_VERSION:
        raise Refused(
            "unsupported_version",
            f"{target} is published under schema version {manifest.get('schema_version')} and name normalisation version "
            f"{manifest.get('normalization_version')}; this consumer reads {SCHEMA_VERSION} and {NORMALIZATION_VERSION}. Upgrade it.",
        )

    if held is None:
        chain, why_full = None, "nothing is held yet"
    elif args.full:
        chain, why_full = None, "a full load was asked for"
    elif held_is_withdrawn:
        chain, why_full = None, f"the publisher withdrew {held['version']}, the version held"
    elif version_key(target) < version_key(held["version"]):
        chain, why_full = None, f"{target} comes before the {held['version']} held"
    else:
        chain, why_full = delta_chain(source, held["version"], target, withdrawn, manifest)

    building = store.new_directory()
    try:
        if chain is not None:
            try:
                apply_deltas(source, store, held, chain, manifest, building)
                how = f"from {len(chain)} delta(s) after {held['version']}"
            except DoesNotApply as reason:
                shutil.rmtree(building)
                building = store.new_directory()
                why_full = f"the deltas did not apply: {reason}"
                chain = None
        if chain is None:
            load_in_full(source, manifest, building)
            how = f"in full, because {why_full}"
        store.install(building, manifest, manifest_sha256)
    except BaseException:
        shutil.rmtree(building, ignore_errors=True)
        raise
    store.keep_latest(latest_data)
    print(f"Loaded {target} {how}.")
    return 0


def list_freshness(source, today):
    """How one list stands, and why (SCHEMA.md, Freshness).

    Only "out of date" makes the copy not current. "no date" and "long
    unchanged" are warnings: a missing date is almost always the publisher's
    file losing it, and undated lists are often quiet for long stretches.
    """
    if source.get("max_data_age_days") is not None:
        if not source.get("data_as_of"):
            return "no date", "its publisher's file carries no date"
        age = (today - datetime.date.fromisoformat(source["data_as_of"])).days
        state = "out of date" if age > source["max_data_age_days"] else "current"
        return state, f"dated {source['data_as_of']}, {age} days ago; out of date after {source['max_data_age_days']}"
    if source.get("max_unchanged_days") is not None:
        if not source.get("last_changed_in"):
            return "current", "no version has changed it yet"
        changed_on = datetime.date(*version_key(source["last_changed_in"])[:3])
        age = (today - changed_on).days
        state = "long unchanged" if age > source["max_unchanged_days"] else "current"
        return state, f"last changed in {source['last_changed_in']}, {age} days ago; a warning after {source['max_unchanged_days']}"
    return "not judged", "the publisher sets no limit for it"


def status(args):
    store = Store(args.store)
    held = store.held()
    if held is None:
        print("Nothing is held yet. Run sync.")
        return 1
    with open(os.path.join(store.path, "latest.json"), encoding="utf-8") as file:
        latest = json.load(file)

    now = datetime.datetime.now(datetime.timezone.utc)
    current = True
    print(f"Holding {held['version']}, loaded at {held['loaded_at']}.")
    if held["version"] in [entry["version"] for entry in latest.get("withdrawn", [])]:
        current = False
        print(f"The publisher withdrew {held['version']}. Run sync.")
    checked_at = latest.get("checked_at") or latest["generated_at"]
    hours = (now - datetime.datetime.strptime(checked_at, MOMENT_FORMAT).replace(tzinfo=datetime.timezone.utc)).total_seconds() / 3600
    if hours > OUT_OF_DATE_AFTER_HOURS:
        current = False
        print(f"Out of date: the publisher last checked the lists at {checked_at}, {hours:.0f} hours ago.")
    else:
        print(f"The publisher last checked the lists at {checked_at}.")
    for code, source in sorted((latest.get("sources") or {}).items()):
        state, why = list_freshness(source, now.date())
        current = current and state != "out of date"
        print(f"  {code}: {state} ({why})")
    return 0 if current else 1


def trusted_key(text):
    """KEY_ID:PUBLIC_KEY, as a row of the key table in README.md gives them."""
    key_id, _, public_key = text.partition(":")
    try:
        raw = base64.b64decode(public_key, validate=True)
    except ValueError:
        raw = b""
    # A key id is the start of its key's sha256, so a pair that disagrees was copied wrong.
    if len(raw) != 32 or hashlib.sha256(raw).hexdigest()[:16] != key_id:
        raise argparse.ArgumentTypeError(f"{text!r} is not a key id and its public key, as README.md lists them")
    return key_id, VerifyKey(raw)


def version(text):
    if VERSION.match(text) is None:
        raise argparse.ArgumentTypeError(f"{text!r} is not a version, such as 2026.11.01 or 2026.11.01.2")
    return text


def main():
    parser = argparse.ArgumentParser(description="Keep a verified copy of the sanction lists dataset.")
    commands = parser.add_subparsers(dest="command", required=True)
    sync_command = commands.add_parser("sync", help="bring the copy to the version latest.json names, or to --to")
    sync_command.add_argument("--store", required=True, help="the directory the copy is kept in")
    sync_command.add_argument("--trust", required=True, action="append", type=trusted_key, metavar="KEY_ID:PUBLIC_KEY")
    sync_command.add_argument("--source", default=DEFAULT_SOURCE, help="where the dataset is served from")
    sync_command.add_argument("--to", type=version, help="load this version instead, such as an earlier one")
    sync_command.add_argument("--full", action="store_true", help="load every list in full, whatever is held")
    status_command = commands.add_parser("status", help="say which version is held and how fresh each list is")
    status_command.add_argument("--store", required=True)
    args = parser.parse_args()

    try:
        return sync(args) if args.command == "sync" else status(args)
    except Refused as refusal:
        held = Store(args.store).held()
        print(f"Refused ({refusal.code}): {refusal}", file=sys.stderr)
        print(f"Still holding {held['version']}." if held else "Nothing is held.", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
