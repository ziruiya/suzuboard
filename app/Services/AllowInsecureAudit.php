<?php

namespace App\Services;

use App\Models\AdminAuditLog;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * allow_insecure cluster, verdict A (wave7-t2a2-008, 2026-12-25): the field
 * is RETAINED (admin opt-in for self-signed / internal nodes), but every
 * subscription/config build that ships a node with allow_insecure enabled
 * leaves a countable audit trail.
 *
 * One AdminAuditLog row per build that contains at least one insecure node:
 * action = self::ACTION, request_data carries the subscribing user id, the
 * protocol flag, the affected server ids and the exact settings paths that
 * were enabled, so enabled-node builds can be listed and counted from the
 * admin audit log (SystemController audit viewer / SQL on
 * v2_admin_audit_log).
 *
 * This writer must never break subscription delivery: any failure is
 * swallowed and logged as a warning.
 */
final class AllowInsecureAudit
{
    public const ACTION = 'allow_insecure.subscription_build';

    /** Settings paths (inside protocol_settings) that enable insecure TLS. */
    public const PATHS = [
        'tls_settings.allow_insecure',
        'tls.allow_insecure',
        'reality_settings.allow_insecure',
        'allow_insecure',
    ];

    /** @return string[] enabled insecure paths for one server payload */
    public static function enabledPaths(array $server): array
    {
        $settings = $server['protocol_settings'] ?? null;
        if (!is_array($settings)) {
            return [];
        }
        $enabled = [];
        foreach (self::PATHS as $path) {
            if (data_get($settings, $path)) {
                $enabled[] = $path;
            }
        }
        return $enabled;
    }

    /**
     * Record one audit row when the build ships >= 1 allow_insecure node.
     *
     * @param array $servers server payloads about to be rendered
     */
    public static function recordBuild(array $servers, ?string $protocol, $userId = null): void
    {
        try {
            $hits = [];
            foreach ($servers as $server) {
                if (!is_array($server)) {
                    continue;
                }
                $paths = self::enabledPaths($server);
                if ($paths !== []) {
                    $hits[] = ['server_id' => $server['id'] ?? null, 'paths' => $paths];
                }
            }
            if ($hits === []) {
                return;
            }
            if (!Schema::hasTable('v2_admin_audit_log')) {
                return;
            }
            AdminAuditLog::insert([
                'admin_id' => 0, // system actor: the build path, not an admin action
                'action' => self::ACTION,
                'method' => 'BUILD',
                'uri' => 'protocol://' . ($protocol ?: 'unknown'),
                'request_data' => json_encode([
                    'user_id' => $userId,
                    'protocol' => $protocol,
                    'insecure_node_count' => count($hits),
                    'nodes' => $hits,
                ], JSON_UNESCAPED_UNICODE),
                'ip' => null,
                'created_at' => time(),
                'updated_at' => time(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('allow_insecure audit write failed', ['exception_type' => $e::class]);
        }
    }
}
