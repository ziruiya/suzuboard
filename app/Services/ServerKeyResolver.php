<?php

namespace App\Services;

use App\Models\Server;
use App\Utils\Helper;
use Illuminate\Support\Facades\Log;

/**
 * D-P1-02 — single source of truth for a Shadowsocks 2022 node's
 * server key.
 *
 * Before this resolver existed, the key was derived on the fly from
 * the node's creation timestamp (base64 of an MD5 hex prefix) in
 * three places that did not even agree with each other:
 *   - NodeConfigProjection used the node's OWN created_at and only
 *     knew the two AES ciphers (chacha20-poly1305 got null);
 *   - Server::generateServerPassword() used the PARENT's created_at
 *     for child nodes and all three ciphers;
 *   - Server::serverKey() always used the node's own created_at at
 *     a hardcoded 16-byte size.
 * Anyone who roughly knew when a node was created could enumerate
 * the key offline.
 *
 * Resolution rules:
 *   - The key source node is the parent for a child node (the
 *     subscription side's long-standing semantics: a child shares
 *     its parent's server instance), otherwise the node itself.
 *     The transition stage below is likewise read from the source
 *     node.
 *   - If the source node carries a stored key (v2_server.ss2022_key,
 *     base64 of 32 random bytes), the stored key material is the
 *     first cipher-sized slice of that random material,
 *     base64-encoded. It depends on no public value and differs per
 *     node even for nodes created in the same second.
 *   - Otherwise the resolver falls back to the legacy timestamp
 *     derivation: a node that has not been backfilled keeps working
 *     on its derived key.
 *
 * BF A-route addendum (2026-12-12) — staged dual-accept transition.
 * The original D-P1-02 flip was atomic per node: writing the stored
 * key moved the agent projection AND the subscription password to
 * the random key at the same moment, so the agent stopped honouring
 * the legacy key before clients had a chance to refresh their
 * subscriptions. The transition is now staged per node via
 * v2_server.ss2022_key_stage:
 *
 *   stage 1 (dual, subscription still legacy): the stored key
 *     exists; the agent projection advertises BOTH keys in
 *     server_keys (legacy first) while server_key and the
 *     subscription password still resolve to the legacy derivation.
 *     Nothing changes on the wire for users; the agent learns the
 *     new key and can be verified against both.
 *   stage 2 (dual, subscription on the stored key): server_key and
 *     the subscription password resolve to the stored key;
 *     server_keys still advertises both, so clients that have not
 *     refreshed keep working on the legacy key. This is the
 *     "refresh your subscription" window.
 *   stage 3 (closed): only the stored key is advertised or issued.
 *     Nodes created after D-P1-02 are born at this stage — they
 *     never had a legacy key on the wire, so there is nothing to
 *     dual-accept.
 *
 * Stage 0 is the pre-staging default: a node without a stored key
 * resolves legacy-only; a node whose stored key was written before
 * stages existed (stage still 0) resolves stored-only, exactly the
 * original D-P1-02 behaviour.
 *
 * Clearing a node's stored key (ss2022:rollback-key) reverts that
 * node to the legacy derivation at any stage, instantly and on both
 * panel outputs at once, because both outputs read through here.
 *
 * The legacy fallback must be removed (together with
 * Helper::getServerKey and stages 1–2) at closeout, once the fleet
 * inventory shows every shadowsocks node at stage 3.
 *
 * FIX-P1 (2026-12-20) — the timestamp derivation is fenced in:
 *   - The stored random key is the ONLY key material ever
 *     generated: new nodes are born with one (Server::created,
 *     stage 3) and the only other writer is ss2022:backfill-keys
 *     via ensureStoredKey()/generateStoredKey() (random_bytes).
 *     No code path derives a NEW key from created_at.
 *   - The legacy derivation survives ONLY on the acceptance side
 *     of this resolver (recognising the key a not-yet-backfilled
 *     node still runs on, and the stage 1–2 dual-accept window),
 *     and only while the explicit switch
 *     config('ss2022.accept_legacy_key') is on. The switch
 *     defaults to OFF (R2-P1-01 / F-C-02-13, F-P-29-22): it must
 *     be enabled explicitly (SS2022_ACCEPT_LEGACY_KEY=true) for a
 *     bounded migration window while the fleet backfill runs.
 *     While it is off the legacy key is rejected everywhere:
 *     acceptedKeys() never lists it, and effectiveKey() never
 *     issues it (a node without a stored key then resolves to no
 *     key at all instead of the enumerable derivation). Every
 *     actual acceptance of the legacy key is logged as a warning
 *     so the migration window stays observable.
 */
final class ServerKeyResolver
{
    /** Pre-staging default; see the class docblock. */
    public const STAGE_UNSTAGED = 0;

    /** Dual-accept open; subscription still issues the legacy key. */
    public const STAGE_DUAL_SUBSCRIPTION_LEGACY = 1;

    /** Dual-accept open; subscription issues the stored key. */
    public const STAGE_DUAL_SUBSCRIPTION_STORED = 2;

    /** Transition closed for this node; stored key only. */
    public const STAGE_CLOSED = 3;

    /** The node whose key material $node runs with. */
    public static function sourceNode(Server $node): Server
    {
        if ($node->parent_id) {
            $parent = $node->parent;
            if ($parent instanceof Server) {
                return $parent;
            }
        }
        return $node;
    }

    /** The transition stage of $node's key source. */
    public static function stage(Server $node): int
    {
        $stage = self::sourceNode($node)->getAttribute('ss2022_key_stage');
        return is_numeric($stage) ? (int) $stage : self::STAGE_UNSTAGED;
    }

    /**
     * FIX-P1 / R2-P1-01: whether the legacy timestamp-derived key
     * may still be recognised/issued during the staged backfill.
     * Driven by the explicit ss2022.accept_legacy_key config switch
     * (env SS2022_ACCEPT_LEGACY_KEY), default OFF: the fallback here
     * matches the config default (false) so a missing config value
     * can never silently re-open legacy acceptance. Enable it only
     * for a bounded migration window, and only until every
     * shadowsocks node carries a stored key at stage 3.
     */
    public static function legacyKeyAccepted(): bool
    {
        return (bool) config('ss2022.accept_legacy_key', false);
    }

    /**
     * R2-P1-01 (F-P-29-22): accepting the legacy key must never be
     * silent - mirror the warning the switch-off branch already
     * emits so legacy use stays observable in logs. Key material
     * itself is never logged.
     */
    private static function warnLegacyKeyAccepted(Server $source, string $context): void
    {
        Log::warning('ss2022: legacy timestamp-derived key accepted (enumerable derivation; backfill this node and close the migration window)', [
            'server_id' => $source->id,
            'stage' => self::stage($source),
            'context' => $context,
        ]);
    }

    private static function cipherKeySize(Server $node): ?int
    {
        $cipher = data_get($node->protocol_settings, 'cipher');
        return Server::ss2022CipherConfiguration(is_string($cipher) ? $cipher : null)['serverKeySize'] ?? null;
    }

    /**
     * The stored random key of the source node, sliced to the
     * cipher size, or null when the source carries no (usable)
     * stored key.
     */
    private static function storedKey(Server $source, int $size): ?string
    {
        $stored = $source->getAttribute('ss2022_key');
        if (!is_string($stored) || $stored === '') {
            return null;
        }
        $raw = base64_decode($stored, true);
        if ($raw === false || strlen($raw) < $size) {
            Log::warning('ss2022: stored key malformed, treating as absent', [
                'server_id' => $source->id,
            ]);
            return null;
        }
        return base64_encode(substr($raw, 0, $size));
    }

    /**
     * The legacy timestamp derivation for the source node.
     *
     * FIX-P1: acceptance-side ONLY. Callers must gate every use on
     * legacyKeyAccepted(); this value must never be generated for,
     * or issued to, a node that could carry a stored key instead.
     */
    private static function legacyKey(Server $source, int $size): string
    {
        return Helper::getServerKey($source->created_at, $size);
    }

    /**
     * The primary server key for $node: the value the subscription
     * password is built from and the projection's server_key. Null
     * when the node is not a Shadowsocks 2022 node.
     */
    public static function effectiveKey(Server $node): ?string
    {
        if ($node->type !== Server::TYPE_SHADOWSOCKS) {
            return null;
        }
        $size = self::cipherKeySize($node);
        if ($size === null) {
            return null;
        }

        $source = self::sourceNode($node);
        $stored = self::storedKey($source, $size);
        if ($stored === null) {
            if (!self::legacyKeyAccepted()) {
                // FIX-P1: legacy is switched off and this node has
                // not been backfilled — no key may be issued for it
                // (the only candidate would be the enumerable
                // timestamp derivation). Backfill it with
                // ss2022:backfill-keys.
                Log::warning('ss2022: node has no stored key and legacy derivation is disabled; issuing no key', [
                    'server_id' => $source->id,
                ]);
                return null;
            }
            self::warnLegacyKeyAccepted($source, 'effectiveKey:no-stored-key');
            return self::legacyKey($source, $size);
        }
        if (self::stage($node) === self::STAGE_DUAL_SUBSCRIPTION_LEGACY && self::legacyKeyAccepted()) {
            // Stage 1: the agent already advertises both keys, but
            // subscriptions keep issuing the legacy key until the
            // node is advanced — nothing changes for users yet.
            // (With the FIX-P1 switch off, stage 1 falls through to
            // the stored key: legacy is no longer issued at all.)
            self::warnLegacyKeyAccepted($source, 'effectiveKey:stage-1-dual');
            return self::legacyKey($source, $size);
        }
        return $stored;
    }

    /**
     * Every server key the node agent must accept for $node, in
     * preference order (the primary — effectiveKey() — first).
     * During stages 1–2 this is both the legacy derivation and the
     * stored key; outside the transition it is exactly one key.
     * Empty when the node is not a Shadowsocks 2022 node.
     *
     * @return list<string>
     */
    public static function acceptedKeys(Server $node): array
    {
        if ($node->type !== Server::TYPE_SHADOWSOCKS) {
            return [];
        }
        $size = self::cipherKeySize($node);
        if ($size === null) {
            return [];
        }

        $source = self::sourceNode($node);
        $stored = self::storedKey($source, $size);
        if (!self::legacyKeyAccepted()) {
            // FIX-P1: with the switch off the legacy derivation is
            // rejected outright — the accepted set is the stored
            // key alone, or empty for a not-yet-backfilled node.
            return $stored === null ? [] : [$stored];
        }
        if ($stored === null) {
            self::warnLegacyKeyAccepted($source, 'acceptedKeys:no-stored-key');
            return [self::legacyKey($source, $size)];
        }
        $stage = self::stage($node);
        if ($stage === self::STAGE_DUAL_SUBSCRIPTION_LEGACY
            || $stage === self::STAGE_DUAL_SUBSCRIPTION_STORED) {
            self::warnLegacyKeyAccepted($source, 'acceptedKeys:dual-stage');
        }
        return match ($stage) {
            self::STAGE_DUAL_SUBSCRIPTION_LEGACY => array_values(array_unique([
                self::legacyKey($source, $size),
                $stored,
            ])),
            self::STAGE_DUAL_SUBSCRIPTION_STORED => array_values(array_unique([
                $stored,
                self::legacyKey($source, $size),
            ])),
            default => [$stored],
        };
    }

    /** Fresh stored-key material: base64 of 32 random bytes. */
    public static function generateStoredKey(): string
    {
        return base64_encode(random_bytes(32));
    }

    /**
     * Give a shadowsocks node a stored key if it has none. Returns
     * true when a key was written. Never overwrites an existing key:
     * overwriting is a rotation and must go through the runbook.
     *
     * F-BFA-1: when a target stage is given, the key and the stage
     * land in ONE write. The original two-save sequence (key first,
     * stage second) could strand a node at "key written, stage 0"
     * if the process died between the saves — a state that silently
     * behaves like the old atomic flip, is not repaired by re-running
     * backfill (the node already carries a key), and cannot be
     * advanced (advance refuses stage 0). A single save lands both
     * columns or neither.
     */
    public static function ensureStoredKey(Server $node, ?int $stage = null): bool
    {
        if ($node->type !== Server::TYPE_SHADOWSOCKS) {
            return false;
        }
        $stored = $node->getAttribute('ss2022_key');
        if (is_string($stored) && $stored !== '') {
            return false;
        }
        $fill = ['ss2022_key' => self::generateStoredKey()];
        if ($stage !== null) {
            $fill['ss2022_key_stage'] = $stage;
        }
        // F-P-29-24: the "write only when empty" promise must hold
        // across processes, not only in this process's memory view.
        // The write is a single conditional UPDATE (key still null or
        // empty at write time): a concurrent backfill that lands
        // first makes this update affect zero rows, and its key —
        // never ours — is what stays. The in-memory model is synced
        // only when our write actually landed.
        $affected = Server::whereKey($node->id)
            ->where(function ($q) {
                $q->whereNull('ss2022_key')->orWhere('ss2022_key', '');
            })
            ->update($fill);
        if ($affected !== 1) {
            return false;
        }
        $node->forceFill($fill);
        return true;
    }
}
