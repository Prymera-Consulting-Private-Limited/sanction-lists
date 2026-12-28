<?php

/**
 * A reference consumer for the sanction lists dataset.
 *
 * It keeps a copy of the dataset in a directory of your choosing, current to the
 * version the publisher's signed latest.json names, by the steps SCHEMA.md gives
 * under "Consuming the dataset":
 *
 * - the first run loads every list in full;
 * - later runs apply the versions published since, from their deltas, and check
 *   the result against the newest version's signed manifest;
 * - every file is checked against a manifest signed with a key you trust;
 * - anything that does not check out leaves the copy as it was, and a chain of
 *   deltas that cannot be followed is replaced by a full load;
 * - --to loads an earlier version, and a version the publisher withdrew is never
 *   loaded.
 *
 *     php consumer.php sync --store=./sanctions --trust=KEY_ID:PUBLIC_KEY
 *     php consumer.php status --store=./sanctions
 *
 * KEY_ID:PUBLIC_KEY is a row of the table under Signatures in README.md. Give
 * --trust once for each key you trust. --source=URL reads the dataset from
 * somewhere else, --to=VERSION loads that version instead, and --full loads every
 * list in full whatever is held.
 *
 * Your screening reads the copy through state.json: "directory" names the folder
 * that holds one data/<CODE>.ndjson per list, exactly as published.
 *
 * PHP 8.1 or later, with the curl, json and sodium extensions, and nothing else.
 * Exit status: 0 done, 1 refused or not current (the copy is as it was), 2 a
 * mistake on the command line.
 */

declare(strict_types=1);

const DEFAULT_SOURCE = 'https://raw.githubusercontent.com/Prymera-Consulting-Private-Limited/sanction-lists';

// The record shape and the name normalisation this consumer was written for. A
// version published under any other number is refused (SCHEMA.md, Compatibility).
const SCHEMA_VERSION = 1;
const NORMALIZATION_VERSION = 1;

// The publisher sets out to read every list every night, so checked_at should
// never be much more than a day old. It moves only on a night that read them
// all, so a list held back for two days also makes this copy out of date; each
// list's own checked_at says which (see SCHEMA.md, "Freshness").
const OUT_OF_DATE_AFTER_HOURS = 48;

const VERSION_PATTERN = '/^\d{4}\.\d{2}\.\d{2}(\.\d+)?$/';
const MOMENT_FORMAT = 'Y-m-d\TH:i:s\Z';
const OPERATIONS = ['added', 'changed', 'removed'];

/**
 * Something did not check out, so the copy is left as it was. $refusal is one of
 * the codes under "When to refuse" in SCHEMA.md.
 */
final class Refused extends RuntimeException
{
    public function __construct(public readonly string $refusal, string $message)
    {
        parent::__construct($message);
    }
}

/**
 * The deltas cannot bring the copy held to the version wanted. A full load can.
 */
final class DoesNotApply extends RuntimeException {}

/**
 * The published dataset: files at a git ref, as raw.githubusercontent.com serves them.
 */
final class Source
{
    /**
     * @param  array<string, string>  $trustedKeys  key id => the raw 32-byte public key
     */
    public function __construct(private string $baseUrl, private array $trustedKeys) {}

    public function fetch(string $ref, string $path, bool $missingOk = false): ?string
    {
        $handle = $this->request($ref, $path, 60);
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($body === false) {
            throw new Refused('fetch_failed', sprintf('%s at %s could not be fetched: %s.', $path, $ref, curl_error($handle)));
        }
        if ($status === 404 && $missingOk) {
            return null;
        }
        if ($status !== 200) {
            throw new Refused('fetch_failed', sprintf('%s at %s could not be fetched: HTTP %d.', $path, $ref, $status));
        }

        return (string) $body;
    }

    /**
     * Streams one file to $target and returns its sha256, for the caller to check.
     */
    public function download(string $ref, string $path, string $target): string
    {
        $out = fopen($target, 'wb');
        if ($out === false) {
            throw new RuntimeException(sprintf('Cannot write %s.', $target));
        }
        $handle = $this->request($ref, $path, 300);
        curl_setopt($handle, CURLOPT_FILE, $out);
        $finished = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        fclose($out);
        if ($finished === false) {
            throw new Refused('fetch_failed', sprintf('%s at %s could not be fetched: %s.', $path, $ref, curl_error($handle)));
        }
        if ($status !== 200) {
            throw new Refused('fetch_failed', sprintf('%s at %s could not be fetched: HTTP %d.', $path, $ref, $status));
        }

        return (string) hash_file('sha256', $target);
    }

    /**
     * The file's bytes, once its signature has been checked against those very bytes.
     */
    public function verified(string $ref, string $path): string
    {
        $data = (string) $this->fetch($ref, $path);
        $signatureFile = $this->fetch($ref, $path.'.sig', missingOk: true);
        // Only a signature that is not there counts as unsigned. Any other
        // failure to read one stops the run rather than skipping the check.
        if ($signatureFile === null) {
            throw new Refused('not_signed', sprintf('%s at %s has no signature beside it.', $path, $ref));
        }
        $signature = json_decode($signatureFile, true);
        $rawSignature = is_string($signature['signature'] ?? null) ? decodeBase64($signature['signature']) : null;
        if (! is_string($signature['key_id'] ?? null) || ! is_string($signature['algorithm'] ?? null) || $rawSignature === null) {
            throw new Refused('bad_signature', sprintf('%s.sig at %s is not a signature.', $path, $ref));
        }
        if ($signature['algorithm'] !== 'ed25519') {
            throw new Refused('bad_signature', sprintf('%s at %s is signed with %s, not ed25519.', $path, $ref, $signature['algorithm']));
        }
        $key = $this->trustedKeys[$signature['key_id']] ?? null;
        if ($key === null) {
            throw new Refused('unknown_key', sprintf('%s at %s is signed with key %s, which is not one you trust.', $path, $ref, $signature['key_id']));
        }
        if (strlen($rawSignature) !== SODIUM_CRYPTO_SIGN_BYTES || ! sodium_crypto_sign_verify_detached($rawSignature, $data, $key)) {
            throw new Refused('bad_signature', sprintf('%s at %s does not match its signature.', $path, $ref));
        }

        return $data;
    }

    private function request(string $ref, string $path, int $timeout): CurlHandle
    {
        $handle = curl_init(sprintf('%s/%s/%s', rtrim($this->baseUrl, '/'), $ref, $path));
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
        ]);

        return $handle;
    }
}

/**
 * The copy kept on this machine.
 *
 * state.json says which version is held and in which directory. A new version is
 * built in a directory of its own and state.json is replaced in one rename, so
 * whatever reads the copy sees one version or the next, never a mix, and a run
 * that stops part way leaves the version held as it was.
 */
final class Store
{
    public function __construct(public readonly string $path)
    {
        if (! is_dir($path) && ! mkdir($path, 0777, true) && ! is_dir($path)) {
            throw new RuntimeException(sprintf('Cannot create %s.', $path));
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function held(): ?array
    {
        $file = sprintf('%s/state.json', $this->path);

        return is_file($file) ? json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) : null;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function listFile(array $state, string $code): string
    {
        return sprintf('%s/%s/data/%s.ndjson', $this->path, $state['directory'], $code);
    }

    public function newDirectory(): string
    {
        $directory = sprintf('%s/.building-%s', $this->path, bin2hex(random_bytes(6)));
        mkdir($directory);

        return $directory;
    }

    /**
     * Makes the version built in $building the one held, in one step.
     *
     * @param  array<string, mixed>  $manifest
     */
    public function install(string $building, array $manifest, string $manifestSha256): void
    {
        $previous = $this->held();
        $directory = sprintf('%s-%s', $manifest['version'], substr(basename($building), strlen('.building-')));
        rename($building, sprintf('%s/%s', $this->path, $directory));
        $state = [
            'version' => $manifest['version'],
            'directory' => $directory,
            'manifest_sha256' => $manifestSha256,
            'schema_version' => $manifest['schema_version'],
            'normalization_version' => $manifest['normalization_version'],
            'lists' => array_keys($manifest['lists']),
            'loaded_at' => gmdate(MOMENT_FORMAT),
        ];
        replaceFile(sprintf('%s/state.json', $this->path), json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        if ($previous !== null) {
            removeDirectory(sprintf('%s/%s', $this->path, $previous['directory']));
        }
    }

    /**
     * The last latest.json verified, which status judges freshness from.
     */
    public function keepLatest(string $data): void
    {
        replaceFile(sprintf('%s/latest.json', $this->path), $data);
    }

    /**
     * Directories a run left behind when it stopped part way.
     */
    public function removeLeftovers(): void
    {
        $held = $this->held();
        foreach (scandir($this->path) ?: [] as $name) {
            $unfinished = str_starts_with($name, '.building-');
            $replaced = preg_match('/^\d{4}\.\d{2}\.\d{2}(\.\d+)?-/', $name) === 1 && ($held === null || $name !== $held['directory']);
            if ($unfinished || $replaced) {
                removeDirectory(sprintf('%s/%s', $this->path, $name));
            }
        }
    }
}

/**
 * Writes $data to $path in one step: a reader sees the old file or the new one.
 */
function replaceFile(string $path, string $data): void
{
    $temporary = $path.'.tmp';
    file_put_contents($temporary, $data, LOCK_EX);
    rename($temporary, $path);
}

/**
 * Standard base64 with its padding, as SCHEMA.md gives signatures and keys, or
 * null. base64_decode() alone also takes a value with its padding left off.
 */
function decodeBase64(string $text): ?string
{
    $raw = base64_decode($text, true);

    return $raw !== false && base64_encode($raw) === $text ? $raw : null;
}

function removeDirectory(string $path): void
{
    if (! is_dir($path)) {
        return;
    }
    $contents = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($contents as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($path);
}

/**
 * Publishing order: 2026.11.01 before 2026.11.01.2 before 2026.11.02, as
 * version_compare() reads them.
 */
function isBefore(string $version, string $other): bool
{
    return version_compare($version, $other, '<');
}

function isMoment(mixed $value): bool
{
    if (! is_string($value)) {
        return false;
    }
    $moment = DateTimeImmutable::createFromFormat('!'.MOMENT_FORMAT, $value, new DateTimeZone('UTC'));

    return $moment !== false && $moment->format(MOMENT_FORMAT) === $value;
}

/**
 * latest.json, and the versions the publisher has withdrawn (SCHEMA.md, Withdrawn versions).
 *
 * @return array{0: array<string, mixed>, 1: list<string>}
 */
function readLatest(string $data): array
{
    $latest = json_decode($data, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Refused('bad_latest', 'latest.json is not JSON.');
    }
    $version = is_array($latest) ? ($latest['version'] ?? null) : null;
    if (! is_string($version) || preg_match(VERSION_PATTERN, $version) !== 1) {
        throw new Refused('bad_latest', 'latest.json names no version.');
    }
    // Read as arrays, a null passes for a missing key and an empty object for an
    // empty list. Read as objects, neither does.
    $asPublished = json_decode($data);
    $withdrawn = $latest['withdrawn'] ?? [];
    $inForm = (! property_exists($asPublished, 'withdrawn') || is_array($asPublished->withdrawn)) && array_is_list($withdrawn);
    foreach ($inForm ? $withdrawn : [] as $entry) {
        $inForm = $inForm
            && is_array($entry)
            && is_string($entry['version'] ?? null)
            && preg_match(VERSION_PATTERN, $entry['version']) === 1
            && isMoment($entry['withdrawn_at'] ?? null)
            && is_string($entry['reason'] ?? null)
            && $entry['reason'] !== '';
    }
    if (! $inForm) {
        throw new Refused('bad_latest', 'The withdrawn versions in latest.json are not in the published form.');
    }
    $withdrawnVersions = array_column($withdrawn, 'version');
    if (in_array($version, $withdrawnVersions, true)) {
        throw new Refused('bad_latest', sprintf('latest.json points to %s and also withdraws it.', $version));
    }

    return [$latest, $withdrawnVersions];
}

/**
 * The deltas from the version held to the target, or why there are none.
 *
 * versions.json is not signed, so it only proposes the order. Each version's own
 * signed manifest must name the version before it in the chain. Whatever stops
 * the chain being proven means a full load, not a refusal: the version wanted is
 * verified on its own, and a manifest between signed with a key since retired is
 * the usual case.
 *
 * @param  list<string>  $withdrawn
 * @param  array<string, mixed>  $targetManifest
 * @return array{0: list<array{0: string, 1: array<string, mixed>}>|null, 1: string|null} the chain of version and delta block, or null and the reason
 */
function deltaChain(Source $source, string $heldVersion, string $target, array $withdrawn, array $targetManifest): array
{
    try {
        $versions = json_decode((string) $source->fetch('main', 'versions.json'), true);
    } catch (Refused $refusal) {
        return [null, sprintf('versions.json could not be fetched (%s)', $refusal->refusal)];
    }
    if (! is_array($versions) || ! array_is_list($versions)) {
        return [null, 'versions.json could not be read'];
    }
    $order = [];
    foreach ($versions as $entry) {
        if (! is_string($entry['version'] ?? null)) {
            return [null, 'versions.json could not be read'];
        }
        if (! in_array($entry['version'], $withdrawn, true)) {
            $order[] = $entry['version'];
        }
    }
    $from = array_search($heldVersion, $order, true);
    $to = array_search($target, $order, true);
    if ($from === false || $to === false || $to <= $from) {
        return [null, sprintf('%s is not a version before %s in versions.json', $heldVersion, $target)];
    }

    $chain = [];
    $previous = $heldVersion;
    foreach (array_slice($order, $from + 1, $to - $from) as $version) {
        if ($version === $target) {
            $manifest = $targetManifest;
        } else {
            try {
                $manifest = json_decode($source->verified(sprintf('v%s', $version), 'data/manifest.json'), true);
            } catch (Refused $refusal) {
                return [null, sprintf('the manifest of %s could not be verified (%s)', $version, $refusal->refusal)];
            }
            if (! is_array($manifest)) {
                return [null, sprintf('the manifest of %s is not JSON', $version)];
            }
        }
        if (($manifest['version'] ?? null) !== $version || ($manifest['previous_version'] ?? null) !== $previous) {
            return [null, sprintf('the signed manifest of %s does not follow %s', $version, $previous)];
        }
        if (($manifest['delta'] ?? null) === null) {
            return [null, sprintf('%s was published without a delta', $version)];
        }
        $chain[] = [$version, $manifest['delta']];
        $previous = $version;
    }

    return [$chain, null];
}

/**
 * An entry as a data file holds it (SCHEMA.md, Canonical form and hash). An
 * entry in a delta is already in canonical form, so encoding it again without
 * reordering anything gives the published bytes.
 *
 * @param  array<string, mixed>  $entity
 */
function canonicalLine(array $entity): string
{
    return json_encode($entity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/**
 * @return array<string, array{0: string, 1: string}> id => the line and its content_hash, for a list as held
 */
function readEntries(string $path): array
{
    $entries = [];
    $file = fopen($path, 'rb');
    while (($line = fgets($file)) !== false) {
        $line = rtrim($line, "\n");
        $entry = json_decode($line, true);
        if (! is_string($entry['id'] ?? null) || ! is_string($entry['content_hash'] ?? null)) {
            fclose($file);

            throw new DoesNotApply(sprintf('the %s held could not be read', basename($path)));
        }
        $entries[$entry['id']] = [$line, $entry['content_hash']];
    }
    fclose($file);

    return $entries;
}

/**
 * @param  array<string, array{0: string, 1: string}>  $entries
 */
function writeEntries(string $path, array $entries): void
{
    // Ordered by id compared byte by byte, as the publisher orders a data file.
    ksort($entries, SORT_STRING);
    $file = fopen($path, 'wb');
    foreach ($entries as [$line]) {
        fwrite($file, $line."\n");
    }
    fclose($file);
}

/**
 * One delta line, refused unless the copy held is what the line was worked out against.
 *
 * @param  array<string, array{0: string, 1: string}>  $entries
 * @param  array<string, mixed>  $operation
 */
function applyOperation(array &$entries, array $operation): void
{
    $id = (string) ($operation['id'] ?? '');
    $op = $operation['op'] ?? null;
    if (! in_array($op, OPERATIONS, true)) {
        throw new DoesNotApply(sprintf('a delta line for %s is not an added, changed or removed entry', $id));
    }
    $entity = $operation['entity'] ?? null;
    if ($op !== 'removed' && ! (is_array($entity) && is_string($entity['content_hash'] ?? null))) {
        throw new DoesNotApply(sprintf('the delta line for %s carries no entry', $id));
    }
    $held = $entries[$id] ?? null;
    if ($op === 'added' && $held !== null) {
        throw new DoesNotApply(sprintf('%s is added, and is already held', $id));
    }
    if ($op !== 'added' && ($held === null || $held[1] !== ($operation['previous_content_hash'] ?? null))) {
        throw new DoesNotApply(sprintf('%s is %s, and is not held as the delta says it was', $id, $op));
    }
    if ($op === 'removed') {
        unset($entries[$id]);
    } else {
        $entries[$id] = [canonicalLine($entity), $entity['content_hash']];
    }
}

/**
 * Brings the lists held to $manifest's version, then checks them against its signed manifest.
 *
 * @param  array<string, mixed>  $held
 * @param  list<array{0: string, 1: array<string, mixed>}>  $chain
 * @param  array<string, mixed>  $manifest
 */
function applyDeltas(Source $source, Store $store, array $held, array $chain, array $manifest, string $building): void
{
    // Every delta is checked before any list is touched.
    $operations = [];
    $deltaFile = sprintf('%s/delta.ndjson', $building);
    foreach ($chain as [$version, $delta]) {
        if (! hash_equals((string) $delta['sha256'], $source->download(sprintf('v%s', $version), $delta['path'], $deltaFile))) {
            throw new Refused('file_mismatch', sprintf('%s at v%s does not match its signed manifest.', $delta['path'], $version));
        }
        $file = fopen($deltaFile, 'rb');
        while (($line = fgets($file)) !== false) {
            $operation = json_decode($line, true);
            if (! is_array($operation)) {
                fclose($file);

                throw new DoesNotApply(sprintf('%s at v%s could not be read', $delta['path'], $version));
            }
            $operations[(string) ($operation['list'] ?? '')][] = $operation;
        }
        fclose($file);
        unlink($deltaFile);
    }

    mkdir(sprintf('%s/data', $building));
    foreach (array_keys($manifest['lists']) as $code) {
        $heldFile = $store->listFile($held, $code);
        $target = sprintf('%s/data/%s.ndjson', $building, $code);
        if (! isset($operations[$code])) {
            // A list that left the dataset and came back within the chain lands
            // here or in applyOperation(), and a full load replaces it.
            if (! is_file($heldFile)) {
                throw new DoesNotApply(sprintf('%s is not held, and no delta adds it', $code));
            }
            copy($heldFile, $target);

            continue;
        }
        $entries = is_file($heldFile) ? readEntries($heldFile) : [];
        foreach ($operations[$code] as $operation) {
            applyOperation($entries, $operation);
        }
        writeEntries($target, $entries);
    }

    // The publisher checks before publishing that its deltas give its data
    // files byte for byte, so anything else means the copy held had drifted.
    foreach (array_keys($manifest['lists']) as $code) {
        $path = sprintf('data/%s.ndjson', $code);
        if (! hash_equals((string) ($manifest['files'][$path] ?? ''), (string) hash_file('sha256', sprintf('%s/%s', $building, $path)))) {
            throw new DoesNotApply(sprintf('%s does not match the manifest of %s once the deltas are applied', $path, $manifest['version']));
        }
    }
}

/**
 * @param  array<string, mixed>  $manifest
 */
function loadInFull(Source $source, array $manifest, string $building): void
{
    $tag = sprintf('v%s', $manifest['version']);
    if (! is_dir(sprintf('%s/data', $building))) {
        mkdir(sprintf('%s/data', $building));
    }
    foreach (array_keys($manifest['lists']) as $code) {
        $path = sprintf('data/%s.ndjson', $code);
        if (! hash_equals((string) ($manifest['files'][$path] ?? ''), $source->download($tag, $path, sprintf('%s/%s', $building, $path)))) {
            throw new Refused('file_mismatch', sprintf('%s at %s does not match its signed manifest.', $path, $tag));
        }
    }
}

/**
 * @param  array<string, mixed>  $options
 */
function sync(array $options): int
{
    $source = new Source($options['source'] ?? DEFAULT_SOURCE, $options['trust']);
    $store = new Store($options['store']);
    $store->removeLeftovers();
    $held = $store->held();
    $wanted = $options['to'] ?? null;

    $latestData = $source->verified('main', 'latest.json');
    [$latest, $withdrawn] = readLatest($latestData);

    $heldIsWithdrawn = $held !== null && in_array($held['version'], $withdrawn, true);
    if ($wanted !== null) {
        if (in_array($wanted, $withdrawn, true)) {
            throw new Refused('withdrawn', sprintf('%s was withdrawn by the publisher, so it is never loaded.', $wanted));
        }
        $target = $wanted;
    } else {
        // Only a withdrawal moves the published version back. Anything else is
        // an old copy of latest.json being served again.
        if ($held !== null && ! $heldIsWithdrawn && isBefore($latest['version'], $held['version'])) {
            throw new Refused('went_backwards', sprintf('latest.json points to %s, before the %s held, and withdraws nothing held.', $latest['version'], $held['version']));
        }
        $target = $latest['version'];
    }

    if ($held !== null && $held['version'] === $target && ! $heldIsWithdrawn && ! isset($options['full'])) {
        $store->keepLatest($latestData);
        printf("Already holding %s. The publisher last checked the lists at %s.\n", $target, $latest['checked_at'] ?? $latest['generated_at']);

        return 0;
    }

    $tag = sprintf('v%s', $target);
    $manifestData = $source->verified($tag, 'data/manifest.json');
    $manifest = json_decode($manifestData, true);
    if (! is_array($manifest)) {
        throw new Refused('manifest_mismatch', sprintf('The manifest at %s is not JSON.', $tag));
    }
    $manifestSha256 = hash('sha256', $manifestData);
    // A correctly signed manifest of another version, served under this tag,
    // would otherwise load old data as if it were new.
    if (($manifest['version'] ?? null) !== $target) {
        throw new Refused('manifest_mismatch', sprintf('The manifest at %s describes %s, not %s.', $tag, json_encode($manifest['version'] ?? null), $target));
    }
    if ($target === $latest['version'] && ! hash_equals((string) ($latest['manifest_sha256'] ?? ''), $manifestSha256)) {
        throw new Refused('manifest_mismatch', sprintf('The manifest at %s is not the one latest.json names.', $tag));
    }
    if (($manifest['schema_version'] ?? null) !== SCHEMA_VERSION || ($manifest['normalization_version'] ?? null) !== NORMALIZATION_VERSION) {
        throw new Refused('unsupported_version', sprintf(
            '%s is published under schema version %s and name normalisation version %s; this consumer reads %d and %d. Upgrade it.',
            $target,
            json_encode($manifest['schema_version'] ?? null),
            json_encode($manifest['normalization_version'] ?? null),
            SCHEMA_VERSION,
            NORMALIZATION_VERSION,
        ));
    }

    [$chain, $whyFull] = match (true) {
        $held === null => [null, 'nothing is held yet'],
        isset($options['full']) => [null, 'a full load was asked for'],
        $heldIsWithdrawn => [null, sprintf('the publisher withdrew %s, the version held', $held['version'])],
        isBefore($target, $held['version']) => [null, sprintf('%s comes before the %s held', $target, $held['version'])],
        default => deltaChain($source, $held['version'], $target, $withdrawn, $manifest),
    };

    $building = $store->newDirectory();
    try {
        if ($chain !== null) {
            try {
                applyDeltas($source, $store, $held, $chain, $manifest, $building);
                $how = sprintf('from %d delta(s) after %s', count($chain), $held['version']);
            } catch (DoesNotApply $reason) {
                removeDirectory($building);
                $building = $store->newDirectory();
                $whyFull = sprintf('the deltas did not apply: %s', $reason->getMessage());
                $chain = null;
            }
        }
        if ($chain === null) {
            loadInFull($source, $manifest, $building);
            $how = sprintf('in full, because %s', $whyFull);
        }
        $store->install($building, $manifest, $manifestSha256);
    } catch (Throwable $exception) {
        removeDirectory($building);

        throw $exception;
    }
    $store->keepLatest($latestData);
    printf("Loaded %s %s.\n", $target, $how);

    return 0;
}

/**
 * How one list stands, and why (SCHEMA.md, Freshness).
 *
 * Only 'out of date' makes the copy not current. 'no date' and 'long unchanged'
 * are warnings: a missing date is almost always the publisher's file losing it,
 * and undated lists are often quiet for long stretches.
 *
 * @param  array<string, mixed>  $source
 * @return array{0: string, 1: string}
 */
function listFreshness(array $source, DateTimeImmutable $today): array
{
    $daysSince = static fn (string $day): int => (int) round(($today->getTimestamp() - (new DateTimeImmutable($day, new DateTimeZone('UTC')))->getTimestamp()) / 86400);

    if (($source['max_data_age_days'] ?? null) !== null) {
        if (! is_string($source['data_as_of'] ?? null)) {
            return ['no date', "its publisher's file carries no date"];
        }
        $age = $daysSince($source['data_as_of']);

        return [
            $age > $source['max_data_age_days'] ? 'out of date' : 'current',
            sprintf('dated %s, %d days ago; out of date after %d', $source['data_as_of'], $age, $source['max_data_age_days']),
        ];
    }
    if (($source['max_unchanged_days'] ?? null) !== null) {
        if (! is_string($source['last_changed_in'] ?? null)) {
            return ['current', 'no version has changed it yet'];
        }
        $age = $daysSince(str_replace('.', '-', substr($source['last_changed_in'], 0, 10)));

        return [
            $age > $source['max_unchanged_days'] ? 'long unchanged' : 'current',
            sprintf('last changed in %s, %d days ago; a warning after %d', $source['last_changed_in'], $age, $source['max_unchanged_days']),
        ];
    }

    return ['not judged', 'the publisher sets no limit for it'];
}

/**
 * @param  array<string, mixed>  $options
 */
function status(array $options): int
{
    $store = new Store($options['store']);
    $held = $store->held();
    if ($held === null) {
        echo "Nothing is held yet. Run sync.\n";

        return 1;
    }
    $latest = json_decode((string) file_get_contents(sprintf('%s/latest.json', $store->path)), true, 512, JSON_THROW_ON_ERROR);

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $current = true;
    printf("Holding %s, loaded at %s.\n", $held['version'], $held['loaded_at']);
    if (in_array($held['version'], array_column($latest['withdrawn'] ?? [], 'version'), true)) {
        $current = false;
        printf("The publisher withdrew %s. Run sync.\n", $held['version']);
    }
    $checkedAt = $latest['checked_at'] ?? $latest['generated_at'];
    $hours = ($now->getTimestamp() - DateTimeImmutable::createFromFormat('!'.MOMENT_FORMAT, $checkedAt, new DateTimeZone('UTC'))->getTimestamp()) / 3600;
    if ($hours > OUT_OF_DATE_AFTER_HOURS) {
        $current = false;
        printf("Out of date: the publisher last checked the lists at %s, %d hours ago.\n", $checkedAt, (int) round($hours));
    } else {
        printf("The publisher last checked the lists at %s.\n", $checkedAt);
    }
    $sources = $latest['sources'] ?? [];
    ksort($sources, SORT_STRING);
    foreach ($sources as $code => $source) {
        [$state, $why] = listFreshness($source, $now->setTime(0, 0));
        $current = $current && $state !== 'out of date';
        printf("  %s: %s (%s)\n", $code, $state, $why);
    }

    return $current ? 0 : 1;
}

/**
 * @param  list<string>  $arguments
 * @return array<string, mixed>
 */
function options(array $arguments): array
{
    $options = ['trust' => []];
    foreach ($arguments as $argument) {
        if ($argument === '--full') {
            $options['full'] = true;

            continue;
        }
        if (preg_match('/^--(store|trust|source|to)=(.+)$/', $argument, $match) !== 1) {
            throw new InvalidArgumentException(sprintf('%s is not an option this consumer takes.', $argument));
        }
        if ($match[1] === 'trust') {
            [$keyId, $publicKey] = array_pad(explode(':', $match[2], 2), 2, '');
            $raw = decodeBase64($publicKey);
            // A key id is the start of its key's sha256, so a pair that disagrees was copied wrong.
            if ($raw === null || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || substr(hash('sha256', $raw), 0, 16) !== $keyId) {
                throw new InvalidArgumentException(sprintf('%s is not a key id and its public key, as README.md lists them.', $match[2]));
            }
            $options['trust'][$keyId] = $raw;
        } else {
            $options[$match[1]] = $match[2];
        }
    }
    if (isset($options['to']) && preg_match(VERSION_PATTERN, $options['to']) !== 1) {
        throw new InvalidArgumentException(sprintf('%s is not a version, such as 2026.11.01 or 2026.11.01.2.', $options['to']));
    }

    return $options;
}

$command = $argv[1] ?? null;
try {
    $options = options(array_slice($argv, 2));
    if (! in_array($command, ['sync', 'status'], true) || ! isset($options['store']) || ($command === 'sync' && $options['trust'] === [])) {
        throw new InvalidArgumentException('Usage: php consumer.php sync --store=DIR --trust=KEY_ID:PUBLIC_KEY [--source=URL] [--to=VERSION] [--full], or php consumer.php status --store=DIR.');
    }
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(2);
}

try {
    exit($command === 'sync' ? sync($options) : status($options));
} catch (Refused $refusal) {
    $held = (new Store($options['store']))->held();
    fwrite(STDERR, sprintf("Refused (%s): %s\n", $refusal->refusal, $refusal->getMessage()));
    fwrite(STDERR, $held === null ? "Nothing is held.\n" : sprintf("Still holding %s.\n", $held['version']));
    exit(1);
}
