<?php

namespace App\Services;

use App\Models\Server;
use App\Support\TokenMatcher;

/**
 * D-P1-01: per-node credentials replacing the fleet-wide server_token.
 *
 * Storage: only sha256 hashes are persisted (v2_server.node_token_hash,
 * plus a previous-hash grace slot for rotation). Plaintext is returned
 * exactly once, at issuance time, for delivery to the node agent.
 *
 * Binding: a credential authenticates exactly one node — the node whose
 * row carries its hash. Presenting node A credential for node B fails,
 * unlike the legacy global token which authenticated any node_id.
 *
 * Transition (dual-accept): a node that has NOT been issued a per-node
 * credential yet still accepts the legacy global server_token, unless
 * the admin_setting `server_token_legacy_until` deadline has passed.
 * A node that HAS a credential never accepts the global token again:
 * issuance is the narrowing point, per node, with no flag day.
 * Handshake without node_id keeps accepting the global token (it
 * discloses no node data) until the deadline passes.
 */
class NodeCredentialService
{
    public const PREV_GRACE_SECONDS = 86400;

    public static function hash(#[\SensitiveParameter] string $plain): string
    {
        return hash("sha256", $plain);
    }

    public static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** Issue (or rotate) the credential for a node. Returns plaintext once. */
    public static function issue(Server $node, ?int $now = null): string
    {
        $now ??= time();
        $plain = self::generate();
        // F-P-25-13: the read-modify-write now runs in a transaction
        // against a row-locked fresh copy, so two concurrent rotations
        // serialise instead of the later writer clobbering the prev
        // slot with a stale in-memory hash and breaking the grace chain.
        // (Schema note: there is still exactly one prev slot — a second
        // rotation inside the grace window retires the oldest token.
        // Widening that needs a schema change; see build report.)
        \Illuminate\Support\Facades\DB::transaction(function () use ($node, $plain, $now) {
            $fresh = Server::query()->lockForUpdate()->find($node->id) ?? $node;
            $update = ["node_token_hash" => self::hash($plain)];
            if (!empty($fresh->node_token_hash)) {
                $update["node_token_prev_hash"] = $fresh->node_token_hash;
                $update["node_token_prev_expires_at"] = $now + self::PREV_GRACE_SECONDS;
            }
            $fresh->forceFill($update)->save();
            $node->forceFill($update);
        });
        return $plain;
    }

    public static function verifyNode(Server $node, mixed $plain, ?int $now = null): bool
    {
        if (!is_string($plain) || $plain === "" || empty($node->node_token_hash)) {
            return false;
        }
        $now ??= time();
        $candidate = self::hash($plain);
        if (hash_equals((string) $node->node_token_hash, $candidate)) {
            return true;
        }
        if (!empty($node->node_token_prev_hash)
            && (int) ($node->node_token_prev_expires_at ?? 0) >= $now
            && hash_equals((string) $node->node_token_prev_hash, $candidate)) {
            return true;
        }
        return false;
    }

    public static function verifyGlobal(mixed $plain): bool
    {
        // F-P-25-11: fail closed at this layer. An unconfigured/empty
        // global token, or an empty submission, must never authenticate,
        // regardless of how TokenMatcher treats null/empty inputs.
        if (!is_string($plain) || $plain === "") {
            return false;
        }
        $configured = admin_setting("server_token");
        if (!is_string($configured) || $configured === "") {
            return false;
        }
        return TokenMatcher::matches($configured, $plain);
    }

    public static function legacyDeadlinePassed(?int $now = null): bool
    {
        $until = admin_setting("server_token_legacy_until");
        if ($until === null || $until === '') {
            return false; // no deadline configured: transition still open
        }
        if (!is_numeric($until)) {
            // F-P-25-12: a configured-but-non-numeric deadline (e.g. a
            // date string typed into the numeric field) used to fail
            // open forever. Parse a date string if possible; anything
            // unparseable fails closed with a warning, never open-ended.
            $parsed = is_string($until) ? strtotime($until) : false;
            if ($parsed === false) {
                \Illuminate\Support\Facades\Log::warning('[NodeCredential] server_token_legacy_until is not numeric or a parseable date; treating the legacy deadline as passed', ['value' => $until]);
                return true;
            }
            $until = $parsed;
        }
        $now ??= time();
        return $now > (int) $until;
    }

    /** Global token may authenticate this node only during transition. */
    public static function legacyGlobalAcceptedFor(Server $node, ?int $now = null): bool
    {
        if (!empty($node->node_token_hash)) {
            return false; // issued nodes are narrowed immediately
        }
        return !self::legacyDeadlinePassed($now);
    }

    /**
     * F-C-01-1: cert_config.key_content (the node TLS private key) may
     * only be delivered to a credential bound to that node: its per-node
     * credential (classify() === 'node') or the credential of the machine
     * that owns it ('machine', set by ServerV2::authenticateByMachine).
     * The legacy global server token (classify() === 'legacy') and any
     * unclassified caller must receive the config without key_content.
     */
    public static function mayReceiveKeyContent(?string $credentialClass): bool
    {
        return $credentialClass === 'node' || $credentialClass === 'machine';
    }

    /** Return a projected node config with the TLS private key removed. */
    public static function withoutKeyContent(array $config): array
    {
        if (isset($config['cert_config']) && is_array($config['cert_config'])) {
            unset($config['cert_config']['key_content']);
        }
        // F-P-25-09: the projection can also carry two other classes of
        // private key material that previously had no stripping path at
        // all — the REALITY private_key and the ECH key inside
        // tls_settings. Strip them here (top level and one 'config'
        // nesting level, the shape snapshot consumers pass in) so every
        // caller using this single stripping tool is fully covered.
        $strip = static function (array $cfg): array {
            if (isset($cfg['tls_settings']) && is_array($cfg['tls_settings'])) {
                unset($cfg['tls_settings']['private_key']);
                if (isset($cfg['tls_settings']['ech']) && is_array($cfg['tls_settings']['ech'])) {
                    unset($cfg['tls_settings']['ech']['key']);
                }
            }
            return $cfg;
        };
        $config = $strip($config);
        if (isset($config['config']) && is_array($config['config'])) {
            $config['config'] = $strip($config['config']);
        }
        return $config;
    }

    /**
     * Classify a (node, token) pair.
     * Returns one of: node|legacy|invalid (plus handshake when no node).
     */
    public static function classify(?Server $node, mixed $plain, ?int $now = null): string
    {
        if ($node !== null && self::verifyNode($node, $plain, $now)) {
            return "node";
        }
        if (self::verifyGlobal($plain)) {
            if ($node === null) {
                return self::legacyDeadlinePassed($now) ? "invalid" : "handshake";
            }
            return self::legacyGlobalAcceptedFor($node, $now) ? "legacy" : "invalid";
        }
        return "invalid";
    }

}
