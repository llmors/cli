<?php

declare(strict_types=1);

namespace Llmor\Cli\Sync;

use JsonException;

/**
 * Binds manifest app declarations to the numeric ids they own, in `llmor.lock`
 * next to the manifest.
 *
 * Functions reconcile by `function_key`, but an app has no such field: `app_type`
 * names the *type* and is deliberately not unique per vendor, so a record's only
 * identity is its id. This file is what makes `support_bot` in the manifest mean the
 * same app on every machine, and it is meant to be **committed**.
 *
 * Entries are keyed by vendor key first, so one manifest can be synced to a staging
 * and a production vendor without the two fighting over ids.
 *
 * Two properties this class exists to guarantee:
 *
 * - **Read-merge-write, never truncate.** A `--app x` run must leave every other
 *   app — and every other vendor's section — exactly as it found it, including keys
 *   written by a future version of the CLI.
 * - **Atomic and immediate.** A create is flushed the moment it happens, via a temp
 *   file and `rename()`. An app that exists remotely but not here is orphaned, and
 *   deleting an app needs super-admin, so a lost id cannot be cleaned up.
 *
 * A `--dry-run` constructs it read-only. That belongs here rather than at each call
 * site: resolution rewrites the file too (a stale entry is forgotten), so a `$dryRun`
 * flag threaded through the writers would still have left that path writing.
 *
 * It also binds `: Client` declarations to the llmor client records they minted or
 * adopted, under `vendors.<vendor>.clients.<declaration>`: `keys.<key>` for the live
 * client of each consumer key, and `retiring` for the previous generation a two-phase
 * rotation keeps alive until the consumer is deployed. Ids and names only — a token
 * never reaches this file.
 *
 * @phpstan-type LockApp array{id: int, app_type: string}
 * @phpstan-type LockClient array{id: int, app_id: int, name: string, undelivered: list<string>}
 * @phpstan-type LockRetiring array{id: int, app_id: int, name: string, key: string}
 */
final class AppLockFile
{
    public const FILE_NAME = 'llmor.lock';

    /**
     * Bumped only for a format change this version could not read.
     *
     * The `app_key` → `app_type` rename did *not* bump it: both spellings are read, and
     * a file written here is still usable by an older CLI — it calls the entry malformed
     * and falls back to adopting by `[name]` + type, which recovers a named app (and may
     * recreate an unnamed one).
     */
    public const VERSION = 1;

    /** The pre-rename spelling of the type field, still read so committed locks resolve. */
    private const LEGACY_TYPE_KEY = 'app_key';

    /** @var array<string, mixed>|null the raw document, loaded lazily */
    private ?array $document = null;

    /** @var list<string> */
    public array $warnings = [];

    private bool $written = false;

    public function __construct(
        public readonly string $path,
        private readonly bool $readOnly = false,
    ) {
    }

    public static function besideManifest(string $manifestPath, bool $readOnly = false): self
    {
        return new self(\dirname($manifestPath).\DIRECTORY_SEPARATOR.self::FILE_NAME, $readOnly);
    }

    /** Whether this run changed the file (used to decide whether to mention it). */
    public function wasWritten(): bool
    {
        return $this->written;
    }

    /**
     * The recorded binding for one declaration, or null when it has never been synced
     * to this vendor. A malformed entry is dropped with a warning rather than failing
     * the run — it is a hand-editable file.
     *
     * An entry still spelling the type `app_key` is normalised, not malformed; it is
     * rewritten by the next {@see record()}.
     *
     * @return LockApp|null
     */
    public function lookup(string $vendorKey, string $declaration): ?array
    {
        $entry = Json::mapOf($this->apps($vendorKey)[$declaration] ?? null);

        $id = Json::idOf($entry['id'] ?? null);
        $appType = Json::stringOf($entry['app_type'] ?? $entry[self::LEGACY_TYPE_KEY] ?? null);

        if (null === $id || '' === $appType) {
            if ([] !== $entry) {
                $this->warnings[] = \sprintf('Ignoring malformed %s entry for app "%s".', self::FILE_NAME, $declaration);
            }

            return null;
        }

        return ['id' => $id, 'app_type' => $appType];
    }

    /**
     * Which declaration owns each id already bound for this vendor. Adoption must not
     * hand the same app to two declarations, or they would overwrite each other
     * forever — and naming the owner is what makes that collision reportable.
     *
     * @return array<string, int> declaration => id
     */
    public function claimedIds(string $vendorKey): array
    {
        $ids = [];
        foreach (\array_keys($this->apps($vendorKey)) as $declaration) {
            $entry = $this->lookup($vendorKey, $declaration);
            if (null !== $entry) {
                $ids[$declaration] = $entry['id'];
            }
        }

        return $ids;
    }

    /**
     * Bind a declaration to an id and flush immediately.
     *
     * @throws SyncException when the file cannot be written — an unrecorded app is an
     *                       unrecoverable leak, so this is fatal rather than a warning
     */
    public function record(string $vendorKey, string $declaration, int $id, string $appType): void
    {
        // A legacy-spelled entry reads back identical, so the up-to-date check has to
        // look at the raw shape — otherwise the file would keep `app_key` forever.
        $legacy = \array_key_exists(self::LEGACY_TYPE_KEY, Json::mapOf($this->apps($vendorKey)[$declaration] ?? null));

        $existing = $this->lookup($vendorKey, $declaration);
        if (!$legacy && null !== $existing && $existing['id'] === $id && $existing['app_type'] === $appType) {
            return;
        }

        $this->mutate($vendorKey, 'apps', static function (array $apps) use ($declaration, $id, $appType): array {
            $apps[$declaration] = ['id' => $id, 'app_type' => $appType];

            return $apps;
        });
    }

    /**
     * Drop a binding whose app no longer exists remotely.
     *
     * Only ever called after the server said the app is gone. A declaration merely
     * removed from the manifest keeps its entry on purpose: the app still exists (and
     * can't be deleted), so re-adding the declaration should re-bind the same app
     * rather than create a duplicate.
     *
     * @throws SyncException
     */
    public function forget(string $vendorKey, string $declaration): void
    {
        if (null === ($this->apps($vendorKey)[$declaration] ?? null)) {
            return;
        }

        $this->mutate($vendorKey, 'apps', static function (array $apps) use ($declaration): array {
            unset($apps[$declaration]);

            return $apps;
        });
    }

    /**
     * The client a `: Client` declaration holds for one consumer key, or null.
     *
     * @return LockClient|null
     */
    public function client(string $vendorKey, string $declaration, string $key): ?array
    {
        $entry = Json::mapOf(Json::mapOf($this->clientSection($vendorKey, $declaration)['keys'] ?? null)[$key] ?? null);

        $id = Json::idOf($entry['id'] ?? null);
        $appId = Json::idOf($entry['app_id'] ?? null);
        if (null === $id || null === $appId) {
            if ([] !== $entry) {
                $this->warnings[] = \sprintf('Ignoring malformed %s entry for client "%s" → %s.', self::FILE_NAME, $declaration, $key);
            }

            return null;
        }

        $undelivered = [];
        foreach (Json::listOf($entry['undelivered'] ?? null) as $sink) {
            if (\is_string($sink) && '' !== $sink) {
                $undelivered[] = $sink;
            }
        }

        return ['id' => $id, 'app_id' => $appId, 'name' => Json::stringOf($entry['name'] ?? null), 'undelivered' => $undelivered];
    }

    /**
     * Every client id any declaration of this vendor holds — live or retiring — so
     * adoption never hands one record to two declarations (`pjas_prod` and
     * `pjas_stage` with overlapping prefixes would otherwise share a token).
     *
     * @param bool $retiring false for only the clients that are some key's current one
     *
     * @return array<int, string> id => "declaration → key"
     */
    public function claimedClientIds(string $vendorKey, bool $retiring = true): array
    {
        $claimed = [];
        foreach (\array_keys($this->clientSections($vendorKey)) as $declaration) {
            $declaration = (string) $declaration;
            foreach (\array_keys(Json::mapOf($this->clientSection($vendorKey, $declaration)['keys'] ?? null)) as $key) {
                $entry = $this->client($vendorKey, $declaration, (string) $key);
                if (null !== $entry) {
                    $claimed[$entry['id']] = $declaration.' → '.$key;
                }
            }
            foreach ($retiring ? $this->retiring($vendorKey, $declaration) : [] as $old) {
                $claimed[$old['id']] = $declaration.' → '.$old['key'].' (retiring)';
            }
        }

        return $claimed;
    }

    /**
     * Bind a consumer key to a client and flush immediately — a minted client nobody
     * recorded is a live credential nobody will ever rotate.
     *
     * @param list<string> $undelivered sinks that did not receive the current token
     *
     * @throws SyncException
     */
    public function recordClient(string $vendorKey, string $declaration, string $key, int $id, int $appId, string $name, array $undelivered = []): void
    {
        $existing = $this->client($vendorKey, $declaration, $key);
        if (null !== $existing && ['id' => $id, 'app_id' => $appId, 'name' => $name, 'undelivered' => $undelivered] === $existing) {
            return;
        }

        $this->mutateClient($vendorKey, $declaration, static function (array $section) use ($key, $id, $appId, $name, $undelivered): array {
            $keys = Json::mapOf($section['keys'] ?? null);
            $entry = ['app_id' => $appId, 'id' => $id, 'name' => $name];
            if ([] !== $undelivered) {
                $entry['undelivered'] = $undelivered;
            }
            $keys[$key] = $entry;
            $section['keys'] = $keys;

            return $section;
        });
    }

    /**
     * Drop a key's binding — after the server said the client is gone.
     *
     * @throws SyncException
     */
    public function forgetClient(string $vendorKey, string $declaration, string $key): void
    {
        if (null === (Json::mapOf($this->clientSection($vendorKey, $declaration)['keys'] ?? null)[$key] ?? null)) {
            return;
        }

        $this->mutateClient($vendorKey, $declaration, static function (array $section) use ($key): array {
            $keys = Json::mapOf($section['keys'] ?? null);
            unset($keys[$key]);
            $section['keys'] = $keys;

            return $section;
        });
    }

    /**
     * The previous generation a two-phase rotation left alive until `clients:retire`.
     *
     * @return list<LockRetiring>
     */
    public function retiring(string $vendorKey, string $declaration): array
    {
        $retiring = [];
        foreach (Json::listOf($this->clientSection($vendorKey, $declaration)['retiring'] ?? null) as $item) {
            $item = Json::mapOf($item);
            $id = Json::idOf($item['id'] ?? null);
            $appId = Json::idOf($item['app_id'] ?? null);
            if (null !== $id && null !== $appId) {
                $retiring[] = ['id' => $id, 'app_id' => $appId, 'name' => Json::stringOf($item['name'] ?? null), 'key' => Json::stringOf($item['key'] ?? null)];
            }
        }

        return $retiring;
    }

    /**
     * @param LockRetiring $entry
     *
     * @throws SyncException
     */
    public function addRetiring(string $vendorKey, string $declaration, array $entry): void
    {
        $this->mutateClient($vendorKey, $declaration, static function (array $section) use ($entry): array {
            $list = Json::listOf($section['retiring'] ?? null);
            $list[] = ['app_id' => $entry['app_id'], 'id' => $entry['id'], 'key' => $entry['key'], 'name' => $entry['name']];
            $section['retiring'] = $list;

            return $section;
        });
    }

    /**
     * @throws SyncException
     */
    public function removeRetiring(string $vendorKey, string $declaration, int $id): void
    {
        $this->mutateClient($vendorKey, $declaration, static function (array $section) use ($id): array {
            $kept = [];
            foreach (Json::listOf($section['retiring'] ?? null) as $item) {
                if (Json::idOf(Json::mapOf($item)['id'] ?? null) !== $id) {
                    $kept[] = $item;
                }
            }
            if ([] === $kept) {
                unset($section['retiring']);
            } else {
                $section['retiring'] = $kept;
            }

            return $section;
        });
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $change
     *
     * @throws SyncException
     */
    private function mutateClient(string $vendorKey, string $declaration, callable $change): void
    {
        $this->mutate($vendorKey, 'clients', static function (array $clients) use ($declaration, $change): array {
            $clients[$declaration] = $change(Json::mapOf($clients[$declaration] ?? null));

            return $clients;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function clientSection(string $vendorKey, string $declaration): array
    {
        return Json::mapOf($this->clientSections($vendorKey)[$declaration] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function clientSections(string $vendorKey): array
    {
        $this->document ??= $this->read();

        $vendors = Json::mapOf($this->document['vendors'] ?? null);

        return Json::mapOf(Json::mapOf($vendors[$vendorKey] ?? null)['clients'] ?? null);
    }

    /**
     * Re-read from disk, apply a change to one section of one vendor, write atomically.
     *
     * The re-read is what keeps two terminals from clobbering each other, and what
     * preserves sections and keys this version doesn't know about.
     *
     * @param 'apps'|'clients'                                     $section
     * @param callable(array<string, mixed>): array<string, mixed> $change
     *
     * @throws SyncException
     */
    private function mutate(string $vendorKey, string $section, callable $change): void
    {
        if ($this->readOnly) {
            return;
        }

        $document = $this->read();

        $vendors = Json::mapOf($document['vendors'] ?? null);
        $vendor = Json::mapOf($vendors[$vendorKey] ?? null);
        $vendor[$section] = $change(Json::mapOf($vendor[$section] ?? null));
        $vendors[$vendorKey] = $vendor;

        $document['version'] = self::VERSION;
        $document['vendors'] = $vendors;

        $this->write($document);
        $this->document = $document;
        $this->written = true;
    }

    /**
     * @return array<string, LockApp|mixed>
     */
    private function apps(string $vendorKey): array
    {
        $this->document ??= $this->read();

        $vendors = Json::mapOf($this->document['vendors'] ?? null);

        return Json::mapOf(Json::mapOf($vendors[$vendorKey] ?? null)['apps'] ?? null);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws SyncException
     */
    private function read(): array
    {
        if (!\is_file($this->path)) {
            return [];
        }

        $raw = @\file_get_contents($this->path);
        if (false === $raw || '' === \trim($raw)) {
            return [];
        }

        try {
            $decoded = \json_decode($raw, true, 32, \JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new SyncException(\sprintf('%s is not valid JSON: %s', $this->path, $e->getMessage()), 0, $e);
        }

        $document = Json::mapOf($decoded);
        $version = Json::intOf($document['version'] ?? null, self::VERSION);

        if ($version > self::VERSION) {
            throw new SyncException(\sprintf('%s was written by a newer llmor (format version %d, this version reads %d) — upgrade with `llmor self-update`.', $this->path, $version, self::VERSION));
        }

        return $document;
    }

    /**
     * Write deterministically — sorted keys, pretty-printed, trailing newline — so a
     * committed file doesn't churn in diffs, and atomically so an interrupted run
     * cannot leave a half-written identity store.
     *
     * @param array<string, mixed> $document
     *
     * @throws SyncException
     */
    private function write(array $document): void
    {
        $document = self::sorted($document);

        try {
            $json = \json_encode($document, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new SyncException(\sprintf('Cannot encode %s: %s', $this->path, $e->getMessage()), 0, $e);
        }

        // Same directory, so the rename stays on one filesystem and is atomic.
        $temp = $this->path.'.tmp';
        if (false === @\file_put_contents($temp, $json."\n")) {
            throw new SyncException(\sprintf('Cannot write %s — the app ids from this run could not be recorded.', $temp));
        }

        if (!@\rename($temp, $this->path)) {
            @\unlink($temp);

            throw new SyncException(\sprintf('Cannot write %s — the app ids from this run could not be recorded.', $this->path));
        }
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    private static function sorted(array $document): array
    {
        $vendors = Json::mapOf($document['vendors'] ?? null);
        \ksort($vendors);

        foreach ($vendors as $key => $vendor) {
            $section = Json::mapOf($vendor);
            $apps = Json::mapOf($section['apps'] ?? null);
            \ksort($apps);
            $section['apps'] = $apps;

            if (isset($section['clients'])) {
                $clients = Json::mapOf($section['clients']);
                \ksort($clients);
                foreach ($clients as $declaration => $client) {
                    $client = Json::mapOf($client);
                    if (isset($client['keys'])) {
                        $keys = Json::mapOf($client['keys']);
                        \ksort($keys);
                        $client['keys'] = $keys;
                    }
                    \ksort($client);
                    $clients[$declaration] = $client;
                }
                $section['clients'] = $clients;
            }
            \ksort($section);
            $vendors[$key] = $section;
        }

        $document['vendors'] = $vendors;
        \ksort($document);

        return $document;
    }
}
