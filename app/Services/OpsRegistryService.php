<?php

namespace App\Services;

use App\Exceptions\OpsRegistryException;
use Illuminate\Support\Facades\Log;

/**
 * BRC Phase 1 (spec section A2): the single resolution layer for the
 * operations registry. Pipeline is fixed:
 *   loadDefaults (repo config/ops-registry.php: structure-only template,
 *     carries no operational values since FIX-F1 / FA-01)
 *   -> loadProductionOverrides (storage/ops-registry.local.json: the
 *     deployment-time registry source, untracked; required whenever the
 *     defaults come from the repository file)
 *   -> validateSchema
 *   -> resolveEffectiveConfig
 *   -> publishValidatedSnapshot
 *   -> getVersion
 *
 * Three states (design DR-02):
 *  1. No valid configuration at all (deployment source absent or corrupt
 *     and no verified snapshot): throw OpsRegistryException, callers must
 *     refuse to serve. The repository template alone never resolves: its
 *     defaults are empty by construction and, when loaded from the repo
 *     file, an absent deployment source is rejected explicitly.
 *  2. A new candidate fails validation: publish is rejected, the previous
 *     valid value keeps serving, an audit log line is written.
 *  3. Files are corrupted at runtime: keep serving the in-memory last valid
 *     snapshot; after a restart, recover from the latest VERIFIED on-disk
 *     snapshot. Never silently fall back to the Git defaults.
 *
 * Publish state machine (R3-A M01): GENERATED -> DISTRIBUTED -> LOADED ->
 * VERIFIED, with an immutable snapshot per version under
 * storage/ops-registry/snapshots/v<version>.json and per-consumer loaded
 * version registration. A publish must not be marked VERIFIED until the
 * key consumers (settings, runtime-config, autoheal) confirm the same
 * version.
 */
class OpsRegistryService
{
    public const STAGE_GENERATED = 'GENERATED';
    public const STAGE_DISTRIBUTED = 'DISTRIBUTED';
    public const STAGE_LOADED = 'LOADED';
    public const STAGE_VERIFIED = 'VERIFIED';

    /** Consumers that must confirm a version before VERIFIED. */
    public const KEY_CONSUMERS = ['settings', 'runtime-config', 'autoheal'];

    private const OVERRIDE_WHITELIST = ['app_url', 'brand', 'download_urls', 'hosts', 'machine_channel'];
    private const BRAND_KEYS = ['logo_url', 'site_name', 'subscribe_title'];
    private const MACHINE_CHANNEL_KEYS = ['panel_url', 'note'];
    private const DOWNLOAD_KEYS = ['android', 'windows', 'macos', 'macos_intel', 'ios'];
    private const HOST_STATUSES = ['active', 'retired', 'observing'];
    private const HOST_ROLES = ['portal', 'issuance', 'callback', 'machine', 'observing'];
    private const HOST_PROBES = ['subscribe_pull', 'http200', 'callback_path', 'observe_only'];

    /** Public fields allowed into runtime-config.js (whitelist, DR-01). */
    private const PUBLIC_KEYS = ['version', 'app_url', 'logo_url', 'site_name', 'subscribe_title', 'download_urls'];

    private ?array $defaultsOverride;
    private string $defaultsPath;
    private string $localPath;
    private string $snapshotDir;
    private string $statePath;

    private ?array $lastValid = null;
    private array $lastSources = [];

    public function __construct(
        ?array $defaults = null,
        ?string $defaultsPath = null,
        ?string $localPath = null,
        ?string $snapshotDir = null
    ) {
        $this->defaultsOverride = $defaults;
        $this->defaultsPath = $defaultsPath ?? (function_exists('config_path') ? config_path('ops-registry.php') : 'config/ops-registry.php');
        $this->localPath = $localPath ?? (function_exists('storage_path') ? storage_path('ops-registry.local.json') : 'storage/ops-registry.local.json');
        $this->snapshotDir = $snapshotDir ?? (function_exists('storage_path') ? storage_path('ops-registry/snapshots') : 'storage/ops-registry/snapshots');
        $this->statePath = dirname($this->snapshotDir) . '/registry-state.json';
    }

    // ------------------------------------------------------------------
    // Loading pipeline
    // ------------------------------------------------------------------

    public function loadDefaults(): array
    {
        if ($this->defaultsOverride !== null) {
            return $this->defaultsOverride;
        }
        if (!is_file($this->defaultsPath)) {
            throw new OpsRegistryException("ops-registry defaults not found: {$this->defaultsPath}");
        }
        try {
            $data = include $this->defaultsPath;
        } catch (\Throwable $e) {
            throw new OpsRegistryException('ops-registry defaults are corrupt: ' . $e->getMessage(), 0, $e);
        }
        if (!is_array($data)) {
            throw new OpsRegistryException('ops-registry defaults did not return an array');
        }
        return $data;
    }

    /**
     * @return array{0: array, 1: bool} [overrides, filePresent]
     * @throws OpsRegistryException on corrupt JSON or non-whitelist keys (fail-loud)
     */
    public function loadProductionOverrides(): array
    {
        if (!is_file($this->localPath)) {
            return [[], false];
        }
        $raw = file_get_contents($this->localPath);
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            $msg = 'ops-registry.local.json is corrupt (not a JSON object)';
            Log::error('[ops-registry] ' . $msg, ['path' => $this->localPath]);
            throw new OpsRegistryException($msg);
        }
        foreach ($data as $key => $value) {
            if (!in_array($key, self::OVERRIDE_WHITELIST, true)) {
                $msg = "ops-registry.local.json contains non-whitelist key '{$key}'";
                Log::error('[ops-registry] fail-loud: ' . $msg);
                throw new OpsRegistryException($msg);
            }
            // F-P-25-23: brand / download_urls / machine_channel must be
            // JSON objects. A scalar shape used to slip through this layer
            // (the sub-key whitelist only ran for arrays) and then crash
            // mergeLayers with a TypeError, which resolveEffectiveConfig
            // does not catch (it only catches OpsRegistryException), so a
            // malformed deployment file took the whole chain down instead
            // of falling back to the last VERIFIED snapshot. Reject here,
            // fail-loud, like the non-whitelist-key case above.
            if (in_array($key, ['brand', 'download_urls', 'machine_channel'], true) && !is_array($value)) {
                $msg = "ops-registry.local.json {$key} must be a JSON object";
                Log::error('[ops-registry] fail-loud: ' . $msg);
                throw new OpsRegistryException($msg);
            }
            if ($key === 'brand' && is_array($value)) {
                foreach ($value as $sub => $_) {
                    if (!in_array($sub, self::BRAND_KEYS, true)) {
                        throw new OpsRegistryException("ops-registry.local.json brand contains non-whitelist key '{$sub}'");
                    }
                }
            }
            if ($key === 'download_urls' && is_array($value)) {
                foreach ($value as $sub => $_) {
                    if (!in_array($sub, self::DOWNLOAD_KEYS, true)) {
                        throw new OpsRegistryException("ops-registry.local.json download_urls contains non-whitelist key '{$sub}'");
                    }
                }
            }
            if ($key === 'machine_channel' && is_array($value)) {
                foreach ($value as $sub => $_) {
                    if (!in_array($sub, self::MACHINE_CHANNEL_KEYS, true)) {
                        throw new OpsRegistryException("ops-registry.local.json machine_channel contains non-whitelist key '{$sub}'");
                    }
                }
            }
        }
        return [$data, true];
    }

    /** Merge defaults + overrides; returns [effective, sources(dotted key => repo|local)]. */
    public function mergeLayers(array $defaults, array $overrides): array
    {
        $effective = $defaults;
        $sources = [];
        foreach (['app_url', 'hosts', 'machine_channel'] as $key) {
            $sources[$key] = array_key_exists($key, $overrides) ? 'local' : 'repo';
            if (array_key_exists($key, $overrides)) {
                $effective[$key] = $overrides[$key];
            }
        }
        foreach (self::BRAND_KEYS as $sub) {
            // F-P-25-23 (defense in depth): never call array_key_exists on
            // a non-array override, whatever the caller handed us.
            $sources['brand.' . $sub] = isset($overrides['brand']) && is_array($overrides['brand']) && array_key_exists($sub, $overrides['brand']) ? 'local' : 'repo';
            if (isset($overrides['brand']) && is_array($overrides['brand']) && array_key_exists($sub, $overrides['brand'])) {
                $effective['brand'][$sub] = $overrides['brand'][$sub];
            }
        }
        foreach (self::DOWNLOAD_KEYS as $sub) {
            $sources['download_urls.' . $sub] = isset($overrides['download_urls']) && is_array($overrides['download_urls']) && array_key_exists($sub, $overrides['download_urls']) ? 'local' : 'repo';
            if (isset($overrides['download_urls']) && is_array($overrides['download_urls']) && array_key_exists($sub, $overrides['download_urls'])) {
                $effective['download_urls'][$sub] = $overrides['download_urls'][$sub];
            }
        }
        $sources['version'] = 'repo';
        $sources['secret_refs'] = 'repo';
        return [$effective, $sources];
    }

    /** Fingerprint of the current source files, for concurrent-change detection. */
    public function sourceFingerprint(): string
    {
        $local = is_file($this->localPath) ? (string) file_get_contents($this->localPath) : '';
        $defaults = $this->defaultsOverride !== null
            ? json_encode($this->defaultsOverride)
            : (is_file($this->defaultsPath) ? (string) file_get_contents($this->defaultsPath) : '');
        return hash('sha256', (string) $defaults . "\n" . $local);
    }

    // ------------------------------------------------------------------
    // Schema validation
    // ------------------------------------------------------------------

    /** @return string[] validation errors (empty = valid) */
    public function validateSchema(array $config): array
    {
        $errors = [];
        foreach (['version', 'updated_at', 'updated_by', 'app_url', 'brand', 'download_urls', 'hosts', 'machine_channel', 'secret_refs'] as $key) {
            if (!array_key_exists($key, $config)) {
                $errors[] = "missing required field: {$key}";
            }
        }
        // F-P-25-31: unknown keys used to pass validation and be baked
        // into immutable snapshots, then served to in-process consumers.
        foreach ($config as $key => $_) {
            if (!in_array($key, ['version', 'updated_at', 'updated_by', 'app_url', 'brand', 'download_urls', 'hosts', 'machine_channel', 'secret_refs'], true)) {
                $errors[] = "unknown top-level field: {$key}";
            }
        }
        if (is_array($config['brand'] ?? null)) {
            foreach ($config['brand'] as $sub => $_) {
                if (!in_array($sub, self::BRAND_KEYS, true)) {
                    $errors[] = "unknown brand field: {$sub}";
                }
            }
        }
        if (is_array($config['machine_channel'] ?? null)) {
            foreach ($config['machine_channel'] as $sub => $_) {
                if (!in_array($sub, self::MACHINE_CHANNEL_KEYS, true)) {
                    $errors[] = "unknown machine_channel field: {$sub}";
                }
            }
        }
        if (is_array($config['download_urls'] ?? null)) {
            foreach ($config['download_urls'] as $sub => $_) {
                if (!in_array($sub, self::DOWNLOAD_KEYS, true)) {
                    $errors[] = "unknown download_urls field: {$sub}";
                }
            }
        }
        if ($errors) {
            return $errors;
        }
        if (!is_int($config['version']) || $config['version'] < 1) {
            $errors[] = 'version must be a positive integer';
        }
        if (!is_string($config['updated_at']) || $config['updated_at'] === '') {
            $errors[] = 'updated_at must be a non-empty string';
        }
        if (!is_string($config['updated_by']) || $config['updated_by'] === '') {
            $errors[] = 'updated_by must be a non-empty string';
        }
        if (!$this->isHttpUrl($config['app_url'] ?? null)) {
            $errors[] = 'app_url must be an http(s) URL';
        }
        $brand = $config['brand'];
        if (!is_array($brand)) {
            $errors[] = 'brand must be an array';
        } else {
            if (!$this->isUrlOrRelative($brand['logo_url'] ?? null)) {
                $errors[] = 'brand.logo_url must be an http(s) URL or site-relative path';
            }
            foreach (['site_name', 'subscribe_title'] as $sub) {
                if (!is_string($brand[$sub] ?? null) || $brand[$sub] === '') {
                    $errors[] = "brand.{$sub} must be a non-empty string";
                }
            }
        }
        $downloads = $config['download_urls'];
        if (!is_array($downloads)) {
            $errors[] = 'download_urls must be an array';
        } else {
            foreach (self::DOWNLOAD_KEYS as $sub) {
                if (!array_key_exists($sub, $downloads)) {
                    $errors[] = "download_urls.{$sub} is missing";
                } elseif ($downloads[$sub] !== null && !$this->isUrlOrRelative($downloads[$sub])) {
                    $errors[] = "download_urls.{$sub} must be null, an http(s) URL or a site-relative path";
                }
            }
        }
        $hosts = $config['hosts'];
        if (!is_array($hosts) || $hosts === []) {
            $errors[] = 'hosts must be a non-empty array';
        } else {
            foreach ($hosts as $i => $entry) {
                if (!is_array($entry)) {
                    $errors[] = "hosts[{$i}] must be an array";
                    continue;
                }
                foreach (['host', 'status', 'role', 'probe'] as $field) {
                    if (!isset($entry[$field]) || !is_string($entry[$field]) || $entry[$field] === '') {
                        $errors[] = "hosts[{$i}].{$field} is missing";
                    }
                }
                if (isset($entry['status']) && !in_array($entry['status'], self::HOST_STATUSES, true)) {
                    $errors[] = "hosts[{$i}].status is not a legal value";
                }
                if (isset($entry['role']) && !in_array($entry['role'], self::HOST_ROLES, true)) {
                    $errors[] = "hosts[{$i}].role is not a legal value";
                }
                if (isset($entry['probe']) && !in_array($entry['probe'], self::HOST_PROBES, true)) {
                    $errors[] = "hosts[{$i}].probe is not a legal value";
                }
            }
            // M02: app_url must reference an active portal host record.
            $appHost = parse_url((string) ($config['app_url'] ?? ''), PHP_URL_HOST);
            $ok = false;
            foreach ($hosts as $entry) {
                if (is_array($entry) && ($entry['host'] ?? null) === $appHost
                    && ($entry['status'] ?? null) === 'active' && ($entry['role'] ?? null) === 'portal') {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                $errors[] = 'app_url does not reference an active portal host record';
            }
        }
        if (!is_array($config['machine_channel']) || !$this->isHttpUrl($config['machine_channel']['panel_url'] ?? null)) {
            $errors[] = 'machine_channel.panel_url must be an http(s) URL';
        }
        if (!is_array($config['secret_refs'])) {
            $errors[] = 'secret_refs must be an array';
        } else {
            foreach ($config['secret_refs'] as $name => $path) {
                if (!is_string($path) || $path === '') {
                    $errors[] = "secret_refs.{$name} must be a non-empty registered path string";
                }
            }
        }
        return $errors;
    }

    private function isHttpUrl($value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }
        $parts = parse_url($value);
        return is_array($parts) && in_array($parts['scheme'] ?? '', ['http', 'https'], true) && !empty($parts['host']);
    }

    private function isUrlOrRelative($value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }
        if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
            return true;
        }
        return $this->isHttpUrl($value);
    }

    // ------------------------------------------------------------------
    // Resolution (three states)
    // ------------------------------------------------------------------

    /**
     * Resolve the effective config. On any load/validation failure, keep
     * serving the last valid value (memory first, then the latest VERIFIED
     * on-disk snapshot); throw only when nothing valid exists (state 1).
     */
    public function resolveEffectiveConfig(): array
    {
        if ($this->lastValid !== null) {
            return $this->lastValid;
        }
        try {
            $defaults = $this->loadDefaults();
            [$overrides, $localPresent] = $this->loadProductionOverrides();
            if (!$localPresent && $this->defaultsOverride === null) {
                // FIX-F1 fail-safe: the repository file is a structure-only
                // template; without the deployment-time source there is no
                // registry to serve. Programmatically injected defaults
                // (tests, embeddings) are exempt: the caller is the source.
                throw new OpsRegistryException('ops-registry deployment source not loaded: ' . $this->localPath . ' is missing; the repository config/ops-registry.php is a structure-only template and never serves as the registry');
            }
            [$effective, $sources] = $this->mergeLayers($defaults, $overrides);
            $errors = $this->validateSchema($effective);
            if ($errors) {
                throw new OpsRegistryException('ops-registry validation failed: ' . implode('; ', $errors));
            }
            $this->lastValid = $effective;
            $this->lastSources = $sources;
            return $effective;
        } catch (OpsRegistryException $e) {
            Log::error('[ops-registry] resolve failed, trying last verified snapshot', ['error' => $e->getMessage()]);
            $snapshot = $this->latestVerifiedSnapshot();
            if ($snapshot !== null) {
                $this->lastValid = $snapshot;
                $this->lastSources = ['*' => 'snapshot'];
                Log::error('[ops-registry] serving last verified snapshot after resolve failure', ['version' => $snapshot['version'] ?? null]);
                return $snapshot;
            }
            throw $e;
        }
    }

    /** Force a fresh resolution (drops the in-memory cache). */
    public function refresh(): array
    {
        $this->lastValid = null;
        $this->lastSources = [];
        return $this->resolveEffectiveConfig();
    }

    public function get(string $dottedKey, $default = null)
    {
        $value = $this->resolveEffectiveConfig();
        foreach (explode('.', $dottedKey) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }
        return $value;
    }

    public function getVersion(): int
    {
        return (int) $this->resolveEffectiveConfig()['version'];
    }

    public function sources(): array
    {
        $this->resolveEffectiveConfig();
        return $this->lastSources;
    }

    public function appUrl(): string
    {
        return (string) $this->get('app_url');
    }

    public function logoUrl(): string
    {
        return (string) $this->get('brand.logo_url');
    }

    // ------------------------------------------------------------------
    // Derived views of hosts[] (never a second hand-maintained source)
    // ------------------------------------------------------------------

    public function hostsByRole(string $role, bool $activeOnly = false): array
    {
        $out = [];
        foreach ($this->resolveEffectiveConfig()['hosts'] as $entry) {
            if (($entry['role'] ?? null) !== $role) {
                continue;
            }
            if ($activeOnly && ($entry['status'] ?? null) !== 'active') {
                continue;
            }
            $out[] = $entry['host'];
        }
        return $out;
    }

    public function portalHosts(bool $activeOnly = true): array
    {
        return $this->hostsByRole('portal', $activeOnly);
    }

    public function issuanceHosts(bool $activeOnly = true): array
    {
        return $this->hostsByRole('issuance', $activeOnly);
    }

    /** Active issuance + portal names, in registry order (autoheal view). */
    public function activeSubscriptionDomains(): array
    {
        $out = [];
        foreach ($this->resolveEffectiveConfig()['hosts'] as $entry) {
            if (($entry['status'] ?? null) === 'active' && in_array($entry['role'] ?? null, ['issuance', 'portal'], true)) {
                $out[] = $entry['host'];
            }
        }
        return $out;
    }

    public function callbackHosts(array $config = null): array
    {
        $config ??= $this->resolveEffectiveConfig();
        $out = [];
        foreach ($config['hosts'] ?? [] as $entry) {
            if (is_array($entry) && ($entry['role'] ?? null) === 'callback') {
                $out[] = $entry['host'];
            }
        }
        sort($out);
        return $out;
    }

    // ------------------------------------------------------------------
    // Secret references (fail-loud, DR-20)
    // ------------------------------------------------------------------

    public function resolveSecretRef(string $name): string
    {
        $refs = $this->resolveEffectiveConfig()['secret_refs'] ?? [];
        if (!array_key_exists($name, $refs)) {
            Log::error('[ops-registry] unknown secret_ref requested', ['name' => $name]);
            throw new OpsRegistryException("unknown secret_ref: {$name}");
        }
        return (string) $refs[$name];
    }

    // ------------------------------------------------------------------
    // Publish: snapshots + state machine (M01)
    // ------------------------------------------------------------------

    public function snapshotPath(int $version): string
    {
        return $this->snapshotDir . "/v{$version}.json";
    }

    /**
     * Validate and publish a candidate. Returns a result array; on any
     * rejection the previous valid value keeps serving and an audit log
     * line is written (state 2). The callback host set is immutable on
     * this path: changing it requires $force=true and is audit logged.
     *
     * @return array{ok: bool, errors: string[], version: ?int}
     */
    public function publish(array $candidate, bool $force = false, ?string $expectedFingerprint = null, string $operator = 'ops:publish'): array
    {
        // F-P-25-24: the fingerprint check, the snapshot-exists check and
        // the snapshot/state writes below are check-then-act sequences.
        // Without a lock, two concurrent publishes of the same version
        // with different content could both pass the immutability check
        // and rename over each other, both returning ok. Serialize the
        // whole publish under an exclusive advisory lock held until the
        // state write has landed.
        $lockDir = dirname($this->snapshotDir);
        if (!is_dir($lockDir) && !@mkdir($lockDir, 0700, true)) {
            Log::error('[ops-registry] publish rejected: cannot create lock directory', ['operator' => $operator]);
            return ['ok' => false, 'errors' => ['cannot create publish lock directory'], 'version' => null];
        }
        $lockHandle = @fopen($lockDir . '/registry-publish.lock', 'c');
        if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
            if ($lockHandle !== false) {
                fclose($lockHandle);
            }
            Log::error('[ops-registry] publish rejected: cannot acquire publish lock', ['operator' => $operator]);
            return ['ok' => false, 'errors' => ['cannot acquire publish lock'], 'version' => null];
        }
        try {
            return $this->publishUnderLock($candidate, $force, $expectedFingerprint, $operator);
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    private function publishUnderLock(array $candidate, bool $force = false, ?string $expectedFingerprint = null, string $operator = 'ops:publish'): array
    {
        $reject = function (array $errors) use ($candidate, $operator) {
            Log::error('[ops-registry] publish rejected', [
                'version' => $candidate['version'] ?? null,
                'operator' => $operator,
                'errors' => $errors,
            ]);
            return ['ok' => false, 'errors' => $errors, 'version' => null];
        };

        if ($expectedFingerprint !== null && !hash_equals($expectedFingerprint, $this->sourceFingerprint())) {
            return $reject(['concurrent modification detected: source files changed during publish']);
        }

        $errors = $this->validateSchema($candidate);
        if ($errors) {
            return $reject($errors);
        }

        // Callback hosts are owned by the payment change flow (M02).
        try {
            $current = $this->resolveEffectiveConfig();
        } catch (OpsRegistryException $e) {
            $current = null;
        }
        if ($current !== null && $this->callbackHosts($current) !== $this->callbackHosts($candidate) && !$force) {
            Log::error('[ops-registry] publish rejected: callback host change attempted on the normal publish path', [
                'operator' => $operator,
                'from' => $this->callbackHosts($current),
                'to' => $this->callbackHosts($candidate),
            ]);
            return $reject(['callback_host is owned by the payment change flow and cannot change on the normal publish path']);
        }
        if ($current !== null && $this->callbackHosts($current) !== $this->callbackHosts($candidate) && $force) {
            Log::error('[ops-registry] AUDIT: callback host changed via explicit force channel', [
                'operator' => $operator,
                'from' => $this->callbackHosts($current),
                'to' => $this->callbackHosts($candidate),
            ]);
        }

        $version = (int) $candidate['version'];

        // Version monotonicity guard (spec A1; review F-1): versions are
        // monotonically increasing. A candidate older than the currently
        // published version is rejected outright -- it must never reset
        // the state machine or resurrect superseded values. Rollback is
        // served from the last verified snapshot, never by re-publishing
        // an old version. A same-version candidate falls through to the
        // snapshot immutability check below (identical content is an
        // idempotent re-publish; different content is rejected there).
        // The force flag does not bypass this guard.
        $publishedVersion = $this->currentPublishedVersion();
        if ($publishedVersion !== null && $version < $publishedVersion) {
            return $reject(["candidate version {$version} is below the currently published version {$publishedVersion} (versions are monotonically increasing)"]);
        }

        $path = $this->snapshotPath($version);
        if (is_file($path)) {
            $existing = json_decode((string) file_get_contents($path), true);
            // F-P-25-25: a corrupt / non-snapshot file at the snapshot
            // path used to fall through silently — publish advanced the
            // state and returned ok while no usable snapshot existed.
            if (!is_array($existing) || !is_array($existing['effective'] ?? null)) {
                return $reject(["snapshot v{$version} already exists but is corrupt (not a decodable snapshot); refusing to publish over it"]);
            }
            if (($existing['effective'] ?? null) != $candidate) {
                return $reject(["snapshot v{$version} already exists with different content (snapshots are immutable)"]);
            }
        } else {
            if (!is_dir($this->snapshotDir) && !mkdir($this->snapshotDir, 0700, true)) {
                return $reject(['cannot create snapshot directory']);
            }
            $payload = [
                'version' => $version,
                'published_at' => date('c'),
                'published_by' => $operator,
                'effective' => $candidate,
                'sources' => $this->lastSources,
            ];
            $tmp = $path . '.tmp' . getmypid();
            if (file_put_contents($tmp, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) === false
                || !rename($tmp, $path)) {
                @unlink($tmp);
                return $reject(['cannot write snapshot file']);
            }
            chmod($path, 0600);
        }

        $this->lastValid = $candidate;
        try {
            $this->writeState([
                'version' => $version,
                'stage' => self::STAGE_GENERATED,
                'consumers' => [],
                'last_verified_version' => $this->readState()['last_verified_version'] ?? null,
                'updated_at' => date('c'),
            ]);
        } catch (OpsRegistryException $e) {
            return $reject([$e->getMessage()]);
        }
        Log::info('[ops-registry] published snapshot', ['version' => $version, 'operator' => $operator, 'stage' => self::STAGE_GENERATED]);
        return ['ok' => true, 'errors' => [], 'version' => $version];
    }

    /**
     * The currently published version: the publish state file is the
     * primary record; the highest snapshot on disk is the floor, so a
     * lost or rewound state file cannot reopen the door to old versions.
     */
    private function currentPublishedVersion(): ?int
    {
        $versions = [];
        $stateVersion = $this->readState()['version'] ?? null;
        if (is_int($stateVersion)) {
            $versions[] = $stateVersion;
        }
        if (is_dir($this->snapshotDir)) {
            foreach (glob($this->snapshotDir . '/v*.json') ?: [] as $file) {
                if (preg_match('/^v(\d+)\.json$/', basename($file), $m) === 1) {
                    $versions[] = (int) $m[1];
                }
            }
        }
        return $versions === [] ? null : max($versions);
    }

    public function readState(): array
    {
        if (!is_file($this->statePath)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($this->statePath), true);
        return is_array($data) ? $data : [];
    }

    private function writeState(array $state): void
    {
        $dir = dirname($this->statePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $tmp = $this->statePath . '.tmp' . getmypid();
        // F-P-25-26: unchecked write failures let publish/setStage/
        // registerConsumerLoad report success while stage and
        // last_verified_version were never persisted.
        if (file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) === false
            || !rename($tmp, $this->statePath)) {
            @unlink($tmp);
            throw new OpsRegistryException("cannot write publish state file: {$this->statePath}");
        }
    }

    public function setStage(string $stage): void
    {
        $order = [self::STAGE_GENERATED, self::STAGE_DISTRIBUTED, self::STAGE_LOADED, self::STAGE_VERIFIED];
        if (!in_array($stage, $order, true)) {
            throw new OpsRegistryException("unknown publish stage: {$stage}");
        }
        $state = $this->readState();
        if ($state === []) {
            throw new OpsRegistryException('no publish in progress');
        }
        // FIX-P11 (F-P-25-18): stages move forward only, and VERIFIED may
        // not be asserted directly — it is earned when every registered
        // consumer has loaded the published version (the same condition
        // registerConsumerLoad() enforces). Previously setStage() skipped
        // both checks, so any caller could jump straight to VERIFIED and
        // stamp last_verified_version for an unverified publish.
        $current = $state['stage'] ?? null;
        if ($current !== null) {
            $currentIndex = array_search($current, $order, true);
            if ($currentIndex !== false && array_search($stage, $order, true) < $currentIndex) {
                throw new OpsRegistryException("publish stage cannot move backwards: {$current} -> {$stage}");
            }
        }
        if ($stage === self::STAGE_VERIFIED) {
            $version = $state['version'] ?? null;
            foreach (self::KEY_CONSUMERS as $name) {
                if (($state['consumers'][$name] ?? null) !== $version) {
                    throw new OpsRegistryException('stage VERIFIED requires all consumers to have loaded the published version');
                }
            }
        }
        $state['stage'] = $stage;
        $state['updated_at'] = date('c');
        if ($stage === self::STAGE_VERIFIED) {
            $state['last_verified_version'] = $state['version'] ?? null;
        }
        $this->writeState($state);
        Log::info('[ops-registry] publish stage advanced', ['version' => $state['version'] ?? null, 'stage' => $stage]);
    }

    /** Register that a consumer loaded a version; advances LOADED/VERIFIED. */
    public function registerConsumerLoad(string $consumer, int $version): void
    {
        // F-P-25-28 (partial): unknown consumers and version mismatches
        // used to be recorded / silently void-returned. Both now fail
        // loud so the caller learns the registration did not happen.
        // The stage-order part of F-P-25-28 (GENERATED may not jump
        // straight to VERIFIED from here) is NOT changed: existing
        // OpsRegistryServiceTest cases pin exactly that transition via
        // this method — see build report, registered for chief review.
        if (!in_array($consumer, self::KEY_CONSUMERS, true)) {
            throw new OpsRegistryException("unknown consumer: {$consumer}");
        }
        $state = $this->readState();
        if (($state['version'] ?? null) !== $version) {
            Log::error('[ops-registry] consumer loaded a version that is not the published one', [
                'consumer' => $consumer, 'loaded' => $version, 'published' => $state['version'] ?? null,
            ]);
            throw new OpsRegistryException("consumer {$consumer} loaded version {$version}, which is not the published version");
        }
        $state['consumers'][$consumer] = $version;
        $key = self::KEY_CONSUMERS;
        $allLoaded = true;
        foreach ($key as $name) {
            if (($state['consumers'][$name] ?? null) !== $version) {
                $allLoaded = false;
                break;
            }
        }
        if ($allLoaded) {
            $state['stage'] = self::STAGE_VERIFIED;
            $state['last_verified_version'] = $version;
        } elseif (($state['stage'] ?? null) === self::STAGE_GENERATED || ($state['stage'] ?? null) === self::STAGE_DISTRIBUTED) {
            $state['stage'] = self::STAGE_LOADED;
        }
        $state['updated_at'] = date('c');
        $this->writeState($state);
    }

    public function publishState(): array
    {
        return $this->readState();
    }

    /** Latest VERIFIED snapshot's effective config, or null. */
    public function latestVerifiedSnapshot(): ?array
    {
        $state = $this->readState();
        $version = $state['last_verified_version'] ?? null;
        if ($version === null && ($state['stage'] ?? null) === self::STAGE_VERIFIED) {
            $version = $state['version'] ?? null;
        }
        if ($version === null) {
            return null;
        }
        $path = $this->snapshotPath((int) $version);
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data) || !is_array($data['effective'] ?? null)) {
            return null;
        }
        // F-P-25-29: a snapshot is trusted because it was VERIFIED; if
        // its content no longer passes the schema (tampered or corrupt
        // in a shape-preserving way) it must not be served as the last
        // valid config on the resolve fallback path either.
        $errors = $this->validateSchema($data['effective']);
        if ($errors) {
            Log::error('[ops-registry] verified snapshot fails schema validation; refusing to serve it', ['version' => $version, 'errors' => $errors]);
            return null;
        }
        return $data['effective'];
    }

    // ------------------------------------------------------------------
    // Generated artifacts (serialized from whitelists only)
    // ------------------------------------------------------------------

    /** Public whitelist view used for runtime-config.js. Never the full registry. */
    public function publicConfig(array $config = null): array
    {
        $config ??= $this->resolveEffectiveConfig();
        return [
            'version' => (int) $config['version'],
            'app_url' => $config['app_url'],
            'logo_url' => $config['brand']['logo_url'],
            'site_name' => $config['brand']['site_name'],
            'subscribe_title' => $config['brand']['subscribe_title'],
            // Unfilled download slots (null / empty) are not published:
            // the public artifact must not enumerate placeholder keys.
            'download_urls' => array_filter(
                $config['download_urls'],
                fn ($v) => is_string($v) && $v !== ''
            ),
        ];
    }

    public function renderRuntimeConfigJs(array $config = null): string
    {
        $public = $this->publicConfig($config);
        $json = json_encode($public, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            // F-P-25-30: invalid UTF-8 used to produce the broken JS
            // 'window.__SUZU_OPS__ = ;' and generateArtifacts wrote it
            // to disk as a normal artifact.
            throw new OpsRegistryException('runtime-config payload is not JSON-encodable: ' . json_last_error_msg());
        }
        // FP-27: the public artifact carries no build comments - internal
        // tool names must not ship in it; version and payload live in the JSON.
        return 'window.__SUZU_OPS__ = ' . $json . ";\n";
    }

    public function renderAutohealDomainsPhp(array $config = null): string
    {
        $config ??= $this->resolveEffectiveConfig();
        $domains = [];
        foreach ($config['hosts'] as $entry) {
            if (($entry['status'] ?? null) === 'active' && in_array($entry['role'] ?? null, ['issuance', 'portal'], true)) {
                $domains[] = $entry['host'];
            }
        }
        $list = implode(', ', array_map(fn ($d) => var_export($d, true), $domains));
        return "<?php\n\n"
            . "// GENERATED by ops:publish from the ops registry hosts[] - do not edit by hand.\n"
            . "// ops-registry version: {$config['version']}\n"
            . "// Active issuance + portal names derived from the canonical hosts[] records.\n"
            . "return [{$list}];\n";
    }

    /** Sentinel truth export (spec A3-3). */
    public function sentinelExport(array $config = null): array
    {
        $config ??= $this->resolveEffectiveConfig();
        return [
            'version' => (int) $config['version'],
            'exported_at' => date('c'),
            'hosts' => $config['hosts'],
        ];
    }

    /**
     * Write the two file artifacts. Throws on failure so the caller can
     * keep the previous valid value serving (state 2).
     *
     * @param array{runtime?: string, autoheal?: string} $targets
     */
    public function generateArtifacts(array $targets, array $config = null): void
    {
        $config ??= $this->resolveEffectiveConfig();
        $contents = [];
        if (isset($targets['runtime'])) {
            $contents[$targets['runtime']] = $this->renderRuntimeConfigJs($config);
        }
        if (isset($targets['autoheal'])) {
            $contents[$targets['autoheal']] = $this->renderAutohealDomainsPhp($config);
        }
        // F-P-25-27: stage every artifact first, back up the current
        // pair, then rename as a pair — a failure part-way rolls the
        // already-replaced artifact back so consumers never read a
        // mixed-version runtime/autoheal combination.
        $staged = [];
        $backups = [];
        try {
            foreach ($contents as $path => $content) {
                $dir = dirname($path);
                if (!is_dir($dir) || !is_writable($dir)) {
                    throw new OpsRegistryException("artifact directory is not writable: {$dir}");
                }
                $tmp = $path . '.tmp' . getmypid();
                if (file_put_contents($tmp, $content, LOCK_EX) === false) {
                    @unlink($tmp);
                    throw new OpsRegistryException("cannot write artifact: {$path}");
                }
                $staged[$path] = $tmp;
            }
            foreach ($staged as $path => $tmp) {
                $backups[$path] = is_file($path) ? $path . '.bak' . getmypid() : null;
                if ($backups[$path] !== null && !copy($path, $backups[$path])) {
                    throw new OpsRegistryException("cannot back up artifact: {$path}");
                }
            }
            foreach ($staged as $path => $tmp) {
                if (!rename($tmp, $path)) {
                    throw new OpsRegistryException("cannot write artifact: {$path}");
                }
                unset($staged[$path]);
            }
        } catch (\Throwable $e) {
            foreach ($backups as $path => $backup) {
                if ($backup !== null && is_file($backup)) {
                    @copy($backup, $path);
                } elseif ($backup === null && !isset($staged[$path])) {
                    // Did not exist before and was already renamed in.
                    @unlink($path);
                }
            }
            throw $e instanceof OpsRegistryException ? $e : new OpsRegistryException($e->getMessage(), 0, $e);
        } finally {
            foreach ($staged as $tmp) {
                @unlink($tmp);
            }
            foreach ($backups as $backup) {
                if ($backup !== null) {
                    @unlink($backup);
                }
            }
        }
    }
}
