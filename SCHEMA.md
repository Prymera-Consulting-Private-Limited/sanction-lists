# Schema

Schema version 1. Name normalisation version 1.

This is the contract between the publisher and whoever reads the dataset: what
each file holds, how to check it, how to keep a copy current and when to refuse
what you are served. Compatibility says what can change without a new version
number and how a new number is announced. Consuming the dataset gives the steps,
which the reference consumers in `examples/`, one in PHP and one in Python,
follow.

## Files

| File | What it is |
| --- | --- |
| `latest.json` | The current version: `version`, `tag`, `previous_version`, `generated_at`, `checked_at`, `manifest_sha256`, `sources`, how fresh each list is (see Freshness), and `withdrawn`, every version the publisher has withdrawn (see Withdrawn versions). |
| `versions.json` | Every version in order, oldest first, each as `version`, `tag`, `previous_version`, `generated_at` and `delta` (as in the manifest). A withdrawn version keeps its entry, marked `"withdrawn": true`. Fetch it from `main`. |
| `data/manifest.json` | For one version: `schema_version` and `normalization_version` (see Compatibility), `version`, `previous_version` (null for the first), `generated_at`, `lists`, `delta`, `changes`, `files`, `validation`, `acceptances` and `provenance`. `delta` is `path`, `sha256`, `bytes` and the `added`, `changed` and `removed` counts of the version's delta file, which is fetched at the version's tag, or null when the version has none; `changes` gives the same three counts. In `lists`, per list: the source file it was built from (name, sha256, size, the publisher's "data as of" date), the code that built it (`parser`, see Parser versions), the number of entries (`entities`), how many of them are in force (`listed`: those without `delisted_on`), how many are of each `entity_type` (`entity_types`), how many records the source repeated and were merged into an entry, a reference differing from an earlier one only in case among them (`merged_duplicates`), the number of rejected records, the data files with their sha256, and `carried_forward_from` when the list was not rebuilt in this version. `files` maps every data and delta file to its sha256. `validation` gives the path, sha256 and size of the version's `data/validation.json`, and `acceptances` who accepted a list a check would have held back, and why (see Validation). `provenance` names the build that published the version (see Provenance). Older manifests lack `listed`, `entity_types` and `merged_duplicates`, and so does a list carried forward from one of them. Manifests published before `validation` and `acceptances` existed lack both, and those published before `provenance` existed lack it. |
| `data/validation.json` | How one version was checked before it was published, and every record in the publishers' files that could not be used (see Validation). It belongs to a version only through that version's manifest. |
| `data/<CODE>.ndjson` | The full current snapshot of one list, one entry per line, ordered by `id` compared byte by byte (`UNSC:10` comes before `UNSC:9`). A list can leave the dataset: from the version that drops it, the manifest no longer lists it and its file is gone, and that version's delta has no lines for it. A list that comes back is all additions in the delta of the version that brings it back. |
| `deltas/<version>.ndjson` | What changed in that version, one operation per line. The lines are grouped by list, in the order the codes are given for `list` under Entry, and ordered by `id` within each list as in a snapshot. That list order is not alphabetical, so the file as a whole need not be in `id` order. A list that did not change has no lines. |
| `latest.json.sig`, `data/manifest.json.sig` | The publisher's signatures of `latest.json` and of the manifest. See Signatures. |
| `examples/` | The reference consumers (see Consuming the dataset). |

Every file uses LF line endings. In an NDJSON file every line ends with one, the
last included, so a file with no lines, such as an empty delta or a list with no
entries, is 0 bytes.

## Compatibility

`schema_version`, in `latest.json` and in every manifest, numbers the layout of the
files and the shape of the records this document describes.
`normalization_version`, in every manifest, numbers how `normalized` names are
made (see Normalised names). Both are 1.

Without a new number, the publisher only adds:

- a key to any object in any file;
- a file;
- a list (a list can also leave the dataset, see Files);
- a value to a set this document lists: an `entity_type`, a name's `type` or
  `strength`, a reference's `scheme`, or a `check` in `data/validation.json`.

Ignore a key, a file or a value you do not know, and never refuse a version for
carrying one. An entry whose `entity_type` you do not know is still a listed
party, and its names are still to be screened.

Anything else takes a new `schema_version`: a key removed, renamed or changed in
what it holds or means, a new `op`, a change to the canonical form or to how
`content_hash` is made, or a change to the steps under Signatures or Consuming
the dataset. A change to the `normalized` form of any name takes a new
`normalization_version`, since a consumer that normalises its own names to match
must change with it.

**A new number is announced at least 90 days ahead.** `README.md` and this
document say what changes and the date from which new versions carry the new
number. No second feed is published alongside: from that date every new version
carries the new number only, and versions already published keep theirs at their
tags. A key due to go is marked deprecated here when its removal is announced.
Refuse a version whose `schema_version` or `normalization_version` you were not
written for, and keep the version you hold (`unsupported_version`, see When to
refuse). A consumer that reads only one number refuses every version published
under the other, so an upgrade made during the notice should read both numbers
until the date has passed.

Signing keys are not numbered here: `README.md` lists the keys in use. It is
rewritten only when a version is published, so a `latest.json` signed with a new
key can reach you before any `README.md` lists that key. Refuse it
(`unknown_key`) and keep the version you hold until you trust the new key.
`README.md` itself is not signed, so check a new key before you trust it.

## Versions

`YYYY.MM.DD` (UTC), then `YYYY.MM.DD.2`, `.3` for further publishes the same day.
Order versions by comparing their dot-separated parts as numbers, a missing
fourth part counting as 1: `2026.11.01` comes before `2026.11.01.2`, which comes
before `2026.11.02`, and `.10` comes after `.9`. Compared as text, they come out
wrong. Each version is an annotated git tag `v<version>`. Tags are never moved or
deleted, so the files of any version can be fetched at its tag.

To stay current, a consumer reads `latest.json` and then either:

- loads every `data/<CODE>.ndjson` at the tag (a full load), or
- applies, in order, the `deltas/<version>.ndjson` of every version after the one it
  holds, taking the chain from `versions.json` and leaving out withdrawn versions
  (see Withdrawn versions).

`versions.json` is not signed. Before applying a chain, check it against the signed
manifests: each version's manifest, fetched and verified at its own tag, must name
the version before it in the chain as `previous_version`. If any does not, or
cannot be fetched or verified, there is no chain: load the full snapshot of the
version you want instead.

A full load should remove entries the snapshot no longer contains. After applying a
delta chain, the consumer holds exactly what a full load of the last version gives.
From the first version whose `SCHEMA.md` carries this sentence, the publisher checks
this before it publishes a version with a delta: applied to the data files of the
version before, the delta must give every one of the version's data files byte for
byte, or the version is not published. Earlier versions were not checked when they
were published. The deltas of 2026.09.25 to 2026.10.20 were checked afterwards, and
each gives its version's data files.

A version is published only when something changed, or when a person accepted a
list a check would have held back (see Acceptances). `checked_at` in `latest.json`
is when the publisher last read every source in one run, whether or not that
produced a version: on a
day when nothing changed it moves forward and the version stays the same. A consumer
can tell a quiet week from a dataset nobody is maintaining by its age. On a night
that could not read one list, or held back its changes, it does not move, even
though the other lists were read and a version may have been published, so it can
be earlier than `generated_at`. Each list's own `checked_at` then says which lists
were read (see Freshness). Versions
published before `checked_at` existed lack it; read `generated_at` in its place.

### Withdrawn versions

A version found to be wrong after it was published is withdrawn, never deleted.
`latest.json` then points back to the last good version, and its `withdrawn` lists
every version ever withdrawn, oldest first:

```json
"withdrawn": [
    {"version": "2026.11.03", "withdrawn_at": "2026-11-03T09:14:00Z", "reason": "Built from a source file cut short in transit."}
]
```

That is the published form: a list, each entry an object whose `version` is a
version as under Versions, whose `withdrawn_at` is UTC in exactly that form, and
whose `reason` is a string that is not empty. The order is the publisher's, and a
consumer need not check it. The list is cumulative: every
`latest.json` published after a withdrawal carries it forward, so a consumer that
was offline on the day still learns of it. A `latest.json` without `withdrawn` has
withdrawn nothing, and `latest.json` never names as its `version` a version it also
withdraws. The withdrawn version keeps its tag, so its files can still be read for
audit, and keeps its entry in `versions.json`, marked `"withdrawn": true`. That mark
is not signed: judge a withdrawal by the list in `latest.json`. Its delta leaves the
`main` branch and stays at its tag, and no manifest published after the withdrawal
lists it in `files`.

When the last good version can no longer be verified, because the key that signed
it has been retired, `latest.json` points forward instead, to a new version
published with the withdrawal. It holds the last good version's data files byte
for byte, signed with a key in use, names the last good version as
`previous_version`, carries every list forward from it (`carried_forward_from`),
and has an empty delta. A consumer treats it as any other version: on the last good
version it applies the empty delta, and on the withdrawn version it loads it in
full.

A consumer should:

- never load a withdrawn version, whether `latest.json` or a person asks for it;
- if it holds a withdrawn version, load in full the version `latest.json` points
  to, which also removes what the withdrawn version added;
- leave withdrawn versions out of a delta chain. The version published after a
  withdrawal follows on from the last good version and names it as
  `previous_version`;
- when it moves to the version `latest.json` names, refuse a `latest.json` whose
  `version` is older than the one it holds, unless that `latest.json` withdraws
  the version it holds. Only a withdrawal moves the published version back, so
  anything else is an old copy being replayed or a mistake at the publisher. Keep
  the version held until it is explained. Going back to a version you name is
  not this (see Going back);
- refuse a `latest.json` whose `withdrawn` is not in the form above. A
  `latest.json` without the key has withdrawn nothing; `null` or an object in its
  place is not the form.

No version had been withdrawn when this section was written, on 30 October 2026.

## Freshness

A dataset checked today can still hold a list whose publisher stopped updating it.
`sources` in `latest.json` says, per list code:

| Field | What it is |
| --- | --- |
| `checked_at` | When the list was last read. A run that carries the list forward leaves the earlier value: a partial publish that did not read it, or a night that could not read it or held back its changes (see below). |
| `data_as_of` | The publisher's own date for its file, as last read (`YYYY-MM-DD`), or null when the file carried none. It can move on a day with no new version, when a publisher re-dates an unchanged file. A run that carries the list forward leaves it as it was. |
| `last_changed_in` | The version that last changed the list's entries. |
| `max_data_age_days` | How old `data_as_of` may get before the list should count as stale. Null for a list whose publisher dates nothing. |
| `max_unchanged_days` | For a list with no date: how long it may go unchanged before a warning. Undated lists are often quiet for long stretches, so this is a warning, not a fault. |

The limits are the publisher's judgement of each list's usual pace. The block
carries no verdict: a status worked out at publish time would itself be stale by
the time you read it, so judge each list against your own clock. DFAT's date is
when its workbook was saved, because its sheet title often carries none.

The publisher's own installations, and the reference consumers, judge a list by
counting whole days from a date to today, both in UTC:

- **With `max_data_age_days`**, from `data_as_of`. More days than the limit, and
  the list is out of date. A null `data_as_of` is a warning, not a stale list: it
  almost always means the publisher's file lost its date, not that the list
  stopped.
- **With only `max_unchanged_days`**, from the day in `last_changed_in` (its first
  three parts). More days than the limit is a warning.
- **With neither**, the list is not judged.

A night that cannot read a list, because its file could not be fetched or could
not be read to its end, or that reads it and has its changes held back by a check
(see Checks), still publishes the other lists. That list is carried forward
as it was last published (`carried_forward_from` in the manifest): its data file
is the same byte for byte, the delta has no lines for it, and its own
`checked_at` and `data_as_of` keep their earlier values. The night's commit,
whether it publishes a version or only records the check, names each list held
back and why. A check that held a list back usually holds it back again each
night until a person has checked it (see Acceptances). A night that can use no
list at all, or holds back a list it cannot carry forward, publishes nothing: a
list never published before, or one published under another `schema_version` or
`normalization_version`, cannot be carried into a version.

`checked_at` at the top of `latest.json` says when every list was last read in
one run, so it does not move on such a night: it can stand still for days while
the other lists are read and new versions are published. The lists read since
have a later `checked_at` of their own. Judge each list by its own `checked_at`:
a list whose value has stopped while the others move is a list held back.
Only a `latest.json` with no `sources` leaves the one at the top to judge.

Judge them against your clock. The run is nightly, so a list read as usual has a
`checked_at` no more than about a day old. The publisher's own installations, once
updated for this change, count a list out of date once its own `checked_at` is
more than 48 hours old, and name it; they count the whole dataset out of date
only when no list has been read for 48 hours. Judging only the `checked_at` at the
top, as the reference consumers do, is still safe, but it reports the whole
dataset out of date, naming no list, once a single list has been held back that
long, and also when different lists are held back on different nights though
each is still read in time. A list past its `max_data_age_days`, or a
`checked_at` that old, does not make the entries you hold wrong, only possibly
incomplete: keep screening with them and find out why.

*Until 25 December 2026 this section said to judge the `checked_at` at the top:
the publisher reads every list every night, so it should never be much more than
a day old, and the publisher's own installations counted the dataset out of date
once it was 48 hours old. That held while a night that could not read one list
published nothing at all. Such a night now publishes the other lists, so the one
at the top can stand still while every list but one is still read.*

A list is never published from a file dated earlier than the one it replaces,
or from one that lost the date the last one had, unless a person has checked and
accepted it: until then it is held back, as above. The version that publishes it
then says who accepted it and why, in its manifest's `acceptances` (see
Acceptances). Versions published before `sources` existed lack it.

Some versions have no delta: the first one (there is nothing to compare it with),
and any whose delta would be too large to publish (every entry changed at once).
Their `delta` is null in `versions.json` and in the manifest, and `changes` still
gives the counts. A chain that crosses such a version cannot be applied; load the
full snapshot instead.

A delta can also be empty (0 bytes), in a version that changed no entry: one that
changed only how many records a list rejected, or one a person accepted with no
entry changed. Its `changes` are all 0, and applying it changes nothing.

## Parser versions

`parser` in a list's block in the manifest names the code that built the list's
entries from its source file: `name`, the parser's name, and `version`, a number
that starts at 1 and goes up whenever what that parser makes of the same file
changes. Both OFAC lists are built by one parser and share its version. Each
`name` counts its own versions, so a list moved to another parser can show the
same `version` under a different `name`. When a list's entries change between
two versions and its `parser` changed as well, in its `name` or its `version`,
some of those changes may have come from the code rather than from the source
file. The reverse does not hold: an unchanged `parser` does not prove that a
change came from the source. The publisher's tests hold each version to what the
parser makes of samples of each source, not of every record, so a code change
that alters only records outside those samples, in the parser or in code or
reference data the parsers share, can reach the entries with no version moving.
And the number follows the code, not the machine it runs on: a different ICU
there can change `normalized` names with no version moving.

It is information only. Do not refuse a version, or load it differently, because
of its `parser`. A parser change reaches you as ordinary changes to the entries,
in the delta like any other.

A list carried forward keeps the block it was built with, so its `parser` names
the code that built its entries, which can be older than the code that built the
other lists in the same version. Manifests published before `parser` existed lack
it, and so does a list carried forward from one of them. A version is published
only when something changed or a person accepted a list, and one can rebuild some
lists and carry the rest forward, so a new parser version that changes nothing in
the output first appears in the next version that rebuilds that list.

## Validation

Each version since `validation` appeared in the manifest publishes
`data/validation.json`, which says how the version was checked before it was
published and which records in the publishers' files could not be used:

```json
{
    "checks": [
        {"list": "UNSC", "check": "delta_replay", "outcome": "passed", "figures": {"against": "<the version before>"}},
        {"list": "UNSC", "check": "rejections", "outcome": "passed", "figures": {"rejected": 0, "previous": 0}}
    ],
    "excluded": [
        {"list": "SECO", "locator": "target ssid=…", "reason": "no listing record on this occurrence; treated as a stale copy"}
    ],
    "kept_with_warning": [
        {"list": "THEUKLIST", "locator": "Designation …", "reason": "unreadable date of birth \"…\", kept as raw text"}
    ]
}
```

The file belongs to a version only through that version's manifest: its
`validation` block gives the file's `path`, `sha256` and `bytes`, and the file is
that version's record only when its sha256 matches. The file stays in the
repository from one version to the next, so a `data/validation.json` can sit
beside a manifest with no `validation` block. It is then another version's
record, not that one's, and says nothing about it.

### Checks

`checks` lists every check behind what the version publishes, in this order:
first `delta_replay` for every list, in the order the codes are given for `list` under
Entry; then, for each list rebuilt in this version that the version before also
carried, in the same order, `rejections`, `merged_duplicates`, `removals`,
`additions`, `in_force` (only for a list held to it), `minimum_entities`,
`type_mix` and `data_as_of`. A list carried forward has no change checks: it was
not read, could not be read to its end, or had its changes held back by a check
(see Freshness). In the last case the checks run on that reading, the one that
held it back among them, are left out with it. The first version has nothing to
compare with, so it records no checks at all. *This used to say that `checks`
lists every check the publisher ran, in the order it ran them, and that a list
carried forward was not read. The change checks now run first, list by list,
and are still recorded after `delta_replay`.* Versions published before
`merged_duplicates`, `additions`, `in_force`, `minimum_entities` and `type_mix`
existed record only `rejections`, `removals` and `data_as_of`, and their
`rejections` has no `excluded` or `previous_excluded`.

Each list has its own limits, set by the publisher from how much the list has
changed by before, and they can change from one version to the next. The
figures record the limits each check applied. `refuse_from` is the fewest
entries a change has to involve before a limit can hold a list back: a few
entries are a large share of a small list without being a sign of anything.

| `check` | `figures` | It would hold the list back when |
| --- | --- | --- |
| `delta_replay` | `against`: the version the delta applies to. | Never: a version whose delta, applied to the data files of the version before, does not give every one of its data files byte for byte is not published, and no person can accept it. It is recorded as passed even when the delta was then left out for being too large, because it was replayed before it was dropped. |
| `rejections` | `rejected` and `previous`: how many records were rejected, whether left out or kept with a warning (see Rejected records), in this version and in the version before. `excluded` and `previous_excluded`: how many of them were left out. The version before's are counted from its `excluded`; when its record holds fewer of the list's records than its `rejections`, as for a version published before `data/validation.json`, every one of its rejections is counted. | `excluded` is greater than `previous_excluded`. More records kept with a warning do not hold a list back: those entries are published. Until 2026-10-31 a rise in `rejected` did. |
| `merged_duplicates` | `merged` and `previous`: how many records the source repeated and were merged into an entry (`merged_duplicates` in the manifest), in this version and in the version before, and `refuse_from`. `previous` is null when the version before's manifest has no `merged_duplicates`. | `merged` is at least `refuse_from` more than `previous`. |
| `removals` | `removed`, `previous_entities` (the list's entries in the version before), `max_share_basis_points`, the largest share it may lose at once in hundredths of a percent (200 is 2%), and `refuse_from`. | `removed` is at least `refuse_from`, and more than that share of `previous_entities`. Until 2026-10-31 the share was 200 for every list, any number removed counted, and there was no `refuse_from`. |
| `additions` | `added`, `previous_entities`, `max_share_basis_points`, the largest share of `previous_entities` it may gain at once, and `refuse_from`. | `added` is at least `refuse_from`, and more than that share of `previous_entities`. |
| `in_force` | `listed` and `previous_listed`: how many entries are in force (`listed` in the manifest) in this version and in the version before, `max_share_basis_points`, the largest share of those in force it may lose at once, and `refuse_from`. Only for a list whose file keeps the entries it de-lists, so that it de-lists without removing anything. `previous_listed` is null when the version before's manifest has no `listed`. | `listed` is at least `refuse_from` below `previous_listed`, and below it by more than that share. |
| `minimum_entities` | `entities`, the list's entries in this version, and `min_entities`, the fewest it may have. | `entities` is less than `min_entities`. |
| `type_mix` | `entity_type`, the type whose share of the list moved most (the first in the order `entity_type` gives them under Entry when several moved as much), `share_basis_points` and `previous_share_basis_points`, its share of the list in this version and in the version before, rounded down, `max_shift_points`, how far any type's share may move, in percentage points, and `refuse_from`. The first three are null when the version before's manifest has no `entity_types`, or either version has no entries. | That type's share moved by more than `max_shift_points`, and some type gained or lost at least `refuse_from` entries. |
| `data_as_of` | `data_as_of`, the publisher's date for this file, and `previous`, the date it is compared with: the list's `data_as_of` in the `latest.json` being replaced (see Freshness), which can be newer than the version before's when a daily check saw a re-dated file, and which a reading held back does not move. Each is `YYYY-MM-DD` or null. | `data_as_of` is earlier than `previous`, or is null where `previous` was a full date. |

| `outcome` | Meaning |
| --- | --- |
| `passed` | The check found nothing to hold the list back for. |
| `accepted` | The check would have held the list back, and a person checked the list and accepted it as it is (see Acceptances). |
| `refused` | The check held the list back. No record carries it, because a list held back is carried forward with the checks run on that reading left out (see Checks). This used to say that the record a trial run builds, and does not publish, can carry it; it no longer can. |

Every number is an integer and the record names no time, version being
published or person. So the same source files, checked against the same commit
of this repository (the version before, with any daily checks since) and with
the same lists rebuilt and accepted, give the same bytes.

### Rejected records

`excluded` and `kept_with_warning` hold every record in a publisher's file that
could not be used, each as `list`, `locator` (where it is in the publisher's file,
in a form that depends on the publisher) and `reason`, by list in the order the
codes are given for `list` under Entry, then in the order the parser read them.
An entry with no name is known only once every record of its list is read and
merged, so those come last in their list. For a list rebuilt in this version
the two hold as many records as its `rejections` in the manifest.

- `excluded`: this record of the publisher's file was not used. That is not
  always the same as the entry being absent from the data. SECO repeats some
  targets, and a copy with no listing record is excluded as a stale copy while
  the target is published from its other occurrence. A DFAT row naming a further
  name whose reference does not continue the entry above it is excluded, and the
  entry it may belong to is published without that name. From 2026-10-31 an
  entry with no name once its repeats are merged is excluded on every list,
  with the locator `reference <publisher_reference>` and the reason `no name`,
  as are a SECO target with no `ssid` and a DFAT row that has values but no
  Reference.
- `kept_with_warning`: the entry was published, but a detail of this record
  could not be read and is kept only as raw text, such as a UK date of birth with
  no year. A reference merged into one that differs from it only in case (see
  Publisher references) is listed here too, since its entry is published under
  the first spelling.

A list carried forward, whether or not it was read that night (see Freshness),
has the records the version before recorded for it, copied once that version's
`data/validation.json` has matched its manifest. What a reading that was held
back rejected is not recorded here. When the version before has no `validation` block, there
is nothing to copy: a list carried forward has no records here, nor in any later
version that carries it forward, until one rebuilds it. That is the case for a
list carried forward since a version published before `validation` existed,
whose `carried_forward_from` manifest has no `validation` block. Its
`rejections` in the manifest still stands.

### Acceptances

`acceptances` in the manifest has one object for each list a person accepted,
and is empty when nobody accepted anything:

| Field | What it is |
| --- | --- |
| `list` | The list code. |
| `checks` | The checks the acceptance overrode, by their names under Checks, in the order they ran. Only a check that would have held the list back is named, and a list none of whose checks would have is not listed. |
| `reason` | Why the person judged the list right as it is: one line in Unicode NFC, with line breaks and other separators and control characters replaced by spaces and characters shown as nothing (format characters, variation selectors and fillers) removed, of at most 200 characters (the current limit, which can change). |
| `accepted_by` | The GitHub login of the person who accepted. In a workflow run, whoever started that attempt of the run, which on a re-run is the person who re-ran it rather than the person who first started it. |
| `run_url` | The workflow run that published the version: an internal run reference, which readers outside the publisher may not be able to open. Null when the version was published outside a workflow run. |

The version's commit message carries the same, one line per list. A version is
published whenever a person accepted a list, even when no entry changed: its delta
is then empty.

## Provenance

`provenance` in the manifest names the build that published the version:

| Field | What it is |
| --- | --- |
| `run_id` | The workflow run that built the version, as a number. |
| `run_attempt` | Which attempt of that run built it, from 1. A run that is re-run keeps its `run_id` and counts up its attempt. |
| `console_commit` | The full sha1 of the publisher's code that built it. |
| `sbom_sha256` | The sha256 of the CycloneDX bill of materials of that code: the packages it ran with, each at its version. The publisher keeps the file; it is not published. Two versions with the same `sbom_sha256` were built by the same code with the same packages. |

All four are internal references, which readers outside the publisher cannot
look up; they let the publisher find the run, the source files it kept, the
code that ran and the packages it ran with. All four are null when the version
was published outside a workflow run. Manifests published before `provenance`
existed lack it.

## Signatures

From the first version published after 2026-09-26, `latest.json` and
`data/manifest.json` each have a detached Ed25519 signature beside them, in a file
of the same name ending `.sig`:

```json
{
    "algorithm": "ed25519",
    "key_id": "<first 16 hex characters of the sha256 of the raw 32-byte public key>",
    "signature": "<base64 of the 64-byte signature>"
}
```

The signature here, and each public key in `README.md`, is standard base64 with
its padding. The signature is over the file's exact bytes as fetched, with no
canonicalisation.
The manifest gives the sha256 of every data and delta file in `files`, and of
`data/validation.json` in `validation`, so one verified manifest vouches for the
whole version. To verify:

1. Fetch the file and its `.sig` from the same ref (the tag for a manifest, `main`
   for `latest.json`).
2. Look up `key_id` among the public keys listed in `README.md`. Refuse an unknown key,
   except on a manifest between the version you hold and the one you load, which
   only proves a delta chain (see Consuming the dataset, step 5).
3. Verify the signature over the bytes you fetched, and only then parse them. For
   example, in PHP: `sodium_crypto_sign_verify_detached($signature, $bytes, $publicKey)`;
   in Python with PyNaCl: `VerifyKey(public_key).verify(bytes, signature)`.
4. Check that the manifest's `version` is the version you asked for. For the latest
   version, also check that the manifest's sha256 is the `manifest_sha256` in
   `latest.json`. Then check each file you download against the manifest's sha256:
   a data or delta file against its entry in `files`, and `data/validation.json`
   against `validation.sha256`.
5. Refuse a file with no `.sig` beside it, unless you load a version published
   before signing began. Every version since 2026.09.29 is signed.

`latest.json` is signed again every day, when `checked_at` moves, and also on a
night that held a list back, when only the `checked_at` of the lists it read
moves (see Freshness). Versions published before signing began have no `.sig`
files.

## Consuming the dataset

A consumer keeps a copy of the lists and brings it to the version `latest.json`
names. These are the steps; each names the section that says what it checks.
Anything refused leaves the copy as it was (see When to refuse).

1. Fetch `latest.json` from `main` and verify it (Signatures). Refuse it if its
   `withdrawn` is not in the published form, or if it withdraws the version it
   names (Withdrawn versions).
2. Choose the version to load: the one `latest.json` names, or one you asked for
   (see Going back). Never load a version `latest.json` withdraws. When you load
   the one `latest.json` names, refuse it if it is older than the one you hold
   and `latest.json` does not withdraw the one you hold (Versions gives the
   order).
3. If you already hold that version, and the publisher has not withdrawn it, you
   are done. Keep the verified `latest.json`: its `checked_at` and `sources` are
   what you judge freshness by (Freshness).
4. Fetch the version's `data/manifest.json` at its tag and verify it. Check that it
   is JSON, that its `version` is the one you asked for and, for the version
   `latest.json` names, that its sha256 is `manifest_sha256`. Refuse it unless its
   `schema_version` and `normalization_version` are numbers you read
   (Compatibility).
5. Load it in full when you hold nothing, when the publisher withdrew the version
   you hold, or when the version wanted comes before it. Otherwise follow the
   deltas, if there is a chain to follow (Versions):
   - take the versions after the one you hold, up to the one wanted, in the order
     of `versions.json` from `main`, leaving out every version `latest.json`
     withdraws;
   - fetch and verify each one's manifest at its own tag. Each must name the
     version before it in the chain as `previous_version` and have a `delta`.
     If one does not, or cannot be fetched or verified, there is no chain, so
     load in full. That is not a refusal: a manifest signed with a key since
     retired is the usual case, and the version wanted is signed with a key in
     use;
   - fetch each delta file at its own version's tag, at `delta.path`, and check
     it against `delta.sha256` (the same sha256 is in `files`).
6. Build the new copy beside the one you hold, never over it.
   - **In full:** fetch `data/<CODE>.ndjson` for every list in the manifest's
     `lists` and check each against `files`.
   - **By deltas:** apply each version's lines to the lists you hold, version by
     version (Delta line). Check each line against what you hold first, matching
     `id` exactly, byte for byte: an `added` `id` is not held, and a `changed` or
     `removed` one is held with `previous_content_hash` as its `content_hash`.
     Write each entry as the line carries it, in canonical form (Canonical form
     and hash), and each list in `id` order. A list the manifest no longer has
     leaves your copy. Then check every list against the manifest's `files`: the
     copy must now be a full load's, byte for byte. If a line cannot be read or
     does not fit, or a list does not match, load the version in full instead.
7. Switch to the new copy in one step, so that whatever screens with it sees one
   version or the other and never a mix, then keep the verified `latest.json`.

The publisher's own installations load in full when more than 90 versions
behind, rather than apply a long chain. A copy you rebuild yourself, as in step
6, need not be stored as files: a database that holds the same entries is the
same copy. The check against `files` is then out of reach, and a count of
entries alone misses an entry changed in place. Either keep the verified files
and load the database from them, or check every entry you hold against its
`content_hash` (Canonical form and hash) as well as each list's count against
the manifest's `entities`.

### A full resync

Load the version `latest.json` names in full, whatever you hold: steps 1 to 4,
then the full load in steps 6 and 7. Run one whenever the copy may have been
changed by anything but these steps, such as a restore from a backup.

### Going back

Name the version and load it in full (steps 1, 2, 4, 6 and 7): a delta only goes
forward. `latest.json` is still fetched and verified first, because you can go
back only to a version it does not withdraw. A version you name is not refused
for being older than the one you hold. You can go back only to one signed with
a key you trust: the versions to 2026.10.17 are signed
with a key since retired, which `README.md` no longer lists, and those before
2026.09.29 are not signed at all. The next run that asks for no version moves
forward again, to the one `latest.json` names.

### When to refuse

A refusal keeps the version you hold, which stays a complete version: screen
with it while you find out why.

| Code | When | What to do |
| --- | --- | --- |
| `fetch_failed` | A file could not be fetched: no answer, or a status other than 200. A `.sig` that is missing is `not_signed`. | Try again later. |
| `not_signed` | `latest.json`, or the manifest of the version you load, has no `.sig` beside it. | Every version since 2026.09.29 is signed, so treat it as tampering. |
| `unknown_key` | The signature of `latest.json`, or of the manifest of the version you load, names a key you do not trust. | See Compatibility on new keys; otherwise treat it as tampering. |
| `bad_signature` | A `.sig` is not in the form under Signatures, is not `ed25519`, or does not match the file's bytes. | Within a few minutes of a publish, try again: GitHub caches each file for up to five minutes, so a file and its signature can briefly disagree. Otherwise treat it as tampering. |
| `manifest_mismatch` | The manifest of the version you load is not JSON, names another version than its tag's, or is not the one `latest.json` names. | As `bad_signature`. |
| `file_mismatch` | A data or delta file does not match the sha256 its manifest gives. | As `bad_signature`. |
| `bad_latest` | `latest.json` names no version, its `withdrawn` is not in the published form, or it withdraws the version it names. | Keep the version you hold until it is explained. |
| `went_backwards` | You load the version `latest.json` names, it is older than the one you hold, and `latest.json` does not withdraw the one you hold. | An old copy is being served, or the publisher made a mistake. Keep the version you hold until it is explained. |
| `withdrawn` | You asked for a version `latest.json` withdraws. | Ask for another. |
| `unsupported_version` | The manifest's `schema_version` or `normalization_version` is one you were not written for. | Upgrade the consumer (see Compatibility). |

Three things are not refused, and the version is loaded in full instead (steps 5
and 6):
- a chain the manifests between do not prove, whatever the reason, including
  one of them under a key you do not trust;
- a delta that does not fit the copy you hold;
- a copy that does not match its manifest once the deltas are applied.

A delta file that does not match its sha256 is still `file_mismatch`.

### The reference consumers

`examples/php/consumer.php` (PHP 8.1 or later, with the curl, json and sodium
extensions) and `examples/python/consumer.py` (Python 3.9 or later, with PyNaCl
from `examples/python/requirements.txt`) take each step above, keep their copy as
files with a `state.json` naming the version held, and print the code of anything
they refuse. Neither loads a version published before signing began. Before any
change to either of them, or to the code that publishes the dataset, is merged,
both are run against a dataset built by that code: from an empty copy to the
latest version, through deltas, a withdrawal, a rollback and each refusal they can
meet. `README.md` says how to run them.

## Entry

```json
{"addresses":[],"content_hash":"…","dates_of_birth":[],"delisted_on":null,"entity_type":"entity","gender":null,"id":"OFAC-SDN:36","identifications":[],"last_updated_on":null,"list":"OFAC-SDN","listed_on":"1986-12-10","measures":["Block","SDN List"],"names":[{"language":null,"normalized":"aerocaribbean airlines","publisher_reference":"19574","script":"Latin","strength":null,"type":"primary","value":"AEROCARIBBEAN AIRLINES"}],"nationalities":[],"places_of_birth":[],"positions":[],"programmes":["CUBA"],"publisher_reference":"36","references":[],"remarks":null,"source":{"list":"OFAC-SDN","url":"https://sanctionssearch.ofac.treas.gov/Details.aspx?id=36"},"titles":[]}
```

Every key is always present. Lists may be empty; scalars may be null.

| Key | Type | Meaning |
| --- | --- | --- |
| `id` | string | `<list code>:<publisher_reference>`. Stable across versions. |
| `list` | string | One of `UNSC`, `SECO`, `OFAC-SDN`, `OFAC-CONSOLIDATED`, `THEUKLIST`, `EU-FINANCIAL-SANCTIONS`, `DFAT`, `CSEMA`. |
| `entity_type` | string | `individual`, `entity`, `vessel` or `aircraft`. |
| `publisher_reference` | string | The publisher's own identifier (see below). |
| `names` | list | Never empty: an entry with no name is left out (see Rejected records). `value`; `type` (`primary`, `alias`, `former`, `variation`, `original_script`); `strength` (`strong`, `good`, `weak` or null, the publisher's own view of how reliable an alias is); `script` and `language` as the publisher states them; `normalized` (below); `publisher_reference`. |
| `dates_of_birth` | list | `raw` as printed; `year`, `month`, `day` when readable; `approximate`; `from`/`to` (`YYYY-MM-DD`) for a stated range. |
| `places_of_birth` | list | `raw`, `city`, `region`, `country`, `country_iso2`. |
| `nationalities` | list | `raw`, `iso2`. Nationality and citizenship both. |
| `addresses` | list | `raw`, `street`, `city`, `region`, `postal_code`, `country`, `country_iso2`. |
| `identifications` | list | `type` (the publisher's label, lower-cased), `number`, `country`, `country_iso2`, `issued_on`, `expires_on`, `note`. |
| `programmes` | list of strings | Sanctions programmes or regimes. |
| `measures` | list of strings | Measures imposed, where the publisher states them. |
| `gender` | string or null | `male` or `female`, where stated. |
| `titles`, `positions` | lists of strings | Honorifics and roles held. |
| `remarks` | string or null | The publisher's free-text notes. |
| `references` | list | `scheme`, `value`: the same designation's key on another list (`un_reference_number`, `eu_reference_number`, `ofsi_group_id`, `ofac_identity_id`, `seco_foreign_identifier`). |
| `listed_on`, `delisted_on`, `last_updated_on` | `YYYY-MM-DD` or null | As the publisher states them. An entry with `delisted_on` is no longer in force. |
| `source` | object | `list`, and `url` of the entry or of the list. |
| `content_hash` | string | sha256 of the entry's canonical form without `content_hash`. |

`iso2` codes are ISO 3166-1 alpha-2 (plus `XK` for Kosovo) and are null when the
publisher's country could not be matched; `raw` always keeps what they printed.

### Publisher references

OFAC: `entity@id`. UN: `DATAID`. EU: `logicalId`. UK: `UniqueID`. SECO: `ssid`.
DFAT: the numeric `Reference`. Canada publishes no identifier, so its reference is
derived: `<country>/<schedule or ->/<item>`, each part slugged. A renumbering by the
publisher appears as a removal and an addition.

No two entries of a list have references that differ only in case, so a
consumer may compare them without case when it searches. Apply a delta by `id`
compared exactly, though: a reference whose case changes is a removal and an
addition, and in `id` order the addition can come first. From 2026-10-31, when a publisher's
file has such a pair, the later record is merged into the first, the entry keeps
the first spelling, and the later one is counted in `merged_duplicates` and
listed under `kept_with_warning` (see Rejected records). None of the versions
published to 2026.10.27 held such a pair.

### Canonical form and hash

Object keys are sorted; strings are Unicode NFC; lists are de-duplicated and
ordered by the canonical encoding of their elements, with `primary` names first;
encoding is JSON without whitespace, with Unicode and slashes unescaped. Every
line in a data file is the canonical form of its entry. To verify an entry,
remove `content_hash`, re-encode canonically and compare the sha256.

Inside a string only `"` and `\` are escaped, as `\"` and `\\`, with the control
characters U+0000 to U+001F, as `\b`, `\f`, `\n`, `\r` and `\t` or as `\u00xx` in
lower case, and U+2028 and U+2029, as `\u2028` and `\u2029`. Every other
character is written as itself, in UTF-8. That is PHP's `json_encode()` with
`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`. In Python it is
`json.dumps(value, ensure_ascii=False, separators=(",", ":"))` with U+2028 and
U+2029 then escaped, on a value whose keys and lists are already in canonical
order, as an entry in a delta line's `entity` is.

### Normalised names

`normalized` is: Unicode NFC → ICU `Any-Latin; Latin-ASCII` transliteration →
lower case → apostrophes and the ayn/hamza marks removed → every run of
punctuation or symbols replaced by a space → whitespace collapsed. Titles are not
removed. It is meant for matching, not display.

## Delta line

```json
{"entity":{…},"id":"UNSC:6907993","list":"UNSC","op":"changed","previous_content_hash":"…"}
```

`op` is `added`, `changed` or `removed`. `entity` is the entry's full new state,
or null when removed. `previous_content_hash` is null when added.

An `added` entry is one the previous version did not hold. A `changed` or
`removed` entry is one it did, and `previous_content_hash` is the `content_hash`
it had there. An `id` has at most one line in a delta.
