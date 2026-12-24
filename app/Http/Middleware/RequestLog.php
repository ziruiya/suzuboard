<?php

namespace App\Http\Middleware;

use App\Models\AdminAuditLog;
use Closure;
use Illuminate\Support\Facades\DB;

class RequestLog
{
    /**
     * AUD-024: the previous filter only removed top-level keys, so nested
     * payloads (node cert_config with private keys, reality key pairs,
     * auth_data, per-user subscribe URLs, …) were written to the audit
     * log in plaintext. Redaction is now recursive: any key whose name
     * contains one of these fragments has every leaf masked, at any
     * depth. Only positional indices and known schema fields retain
     * their keys within sensitive arrays.
     */
    private const SENSITIVE_KEY_FRAGMENTS = [
        'password',
        'passwd',
        'pwd',
        'token',
        'secret',
        'key',
        'cert',
        'private',
        'decryption',
        'uuid',
        'credential',
        'auth',
        'subscribe_url',
        'webhook_url',
    ];

    private const SAFE_SENSITIVE_SUBTREE_KEYS = [
        // Certificate configuration, including DNS issuance fields.
        'domain', 'private_key', 'cert', 'cert_mode', 'dns_provider', 'dns_env', 'email',
        // Payment configuration.
        'credentials', 'key', 'url',
        // Protocol settings defined by the Server model.
        'reality_settings', 'server_name', 'server_port', 'public_key', 'short_id', 'allow_insecure',
        'tls', 'tls_settings', 'ech', 'enabled', 'config', 'query_server_name', 'key_path',
        'config_path', 'encryption', 'decryption',
    ];

    private const REDACTED = '***';

    public function handle($request, Closure $next)
    {
        if (!in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        // A factor change must never commit without its audit row.
        if ($request->routeIs('totp.*')) {
            return DB::transaction(fn () => $this->record($request, $next, true));
        }

        return $this->record($request, $next, false);
    }

    private function record($request, Closure $next, bool $totp)
    {
        $response = $next($request);

        try {
            // F-P-10-17: use the sanctum guard on every path — Admin
            // middleware resolves the actor via sanctum, and the default
            // guard is not guaranteed to be sanctum.
            $admin = $request->user('sanctum');
            if (!$admin || !$admin->is_admin) {
                return $response;
            }

            $action = $totp ? $request->route()->getName() : $this->resolveAction($request->path());
            $data = $totp ? [
                'actor_id' => $admin->id,
                'target_id' => (int) $request->route('userId', $admin->id),
            ] : $this->sanitize($request->all());

            AdminAuditLog::insert([
                'admin_id' => $admin->id,
                'action' => $action,
                'method' => $request->method(),
                'response_status' => $response->getStatusCode(),
                'uri' => $totp ? $request->getPathInfo() : $this->sanitizeUri($request->getRequestUri()),
                // F-P-10-18: never let invalid UTF-8 in the payload turn
                // the audit row's request_data into a silent false/empty
                // value; substitute invalid sequences and keep the row.
                'request_data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'ip' => $request->getClientIp(),
                'created_at' => time(),
                'updated_at' => time(),
            ]);
        } catch (\Throwable $e) {
            if ($totp) {
                throw $e;
            }
            \Log::warning('Audit log write failed', ['exception_type' => $e::class]);
        }

        return $response;
    }

    private function sanitize(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && $this->isSensitiveKey($key)) {
            return $this->maskLeaves($value);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->sanitize($v, is_string($k) ? $k : null);
            }
            return $out;
        }
        if (is_string($value) && strtolower($key ?? '') === 'config') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $this->sanitize($decoded) : self::REDACTED;
        }
        if (is_string($value) && $this->urlHasCredentials($value)) {
            return self::REDACTED;
        }
        return $value;
    }

    private function maskLeaves(mixed $value): array|string
    {
        if (!is_array($value)) {
            return self::REDACTED;
        }

        $out = [];
        $placeholderIndex = 0;
        foreach ($value as $key => $child) {
            if (is_string($key) && !in_array($key, self::SAFE_SENSITIVE_SUBTREE_KEYS, true)) {
                do {
                    $key = 'redacted_key_' . ++$placeholderIndex;
                } while (array_key_exists($key, $value));
            }
            $out[$key] = $this->maskLeaves($child);
        }

        return $out;
    }

    private function urlHasCredentials(string $value): bool
    {
        if (!preg_match('#^(?:https?|wss?)://#i', $value)) {
            return false;
        }

        $url = parse_url($value);
        if ($url === false || isset($url['user']) || isset($url['pass'])) {
            return true;
        }

        parse_str($url['query'] ?? '', $query);
        return $this->sanitize($query) !== $query;
    }

    private function isSensitiveKey(string $key): bool
    {
        $key = strtolower($key);
        foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
            if (str_contains($key, $fragment)) {
                return true;
            }
        }
        return false;
    }

    public function sanitizeUri(string $uri): string
    {
        $qpos = strpos($uri, '?');
        if ($qpos === false) {
            return $uri;
        }
        $path = substr($uri, 0, $qpos);
        $query = [];
        parse_str(substr($uri, $qpos + 1), $query);
        $query = $this->sanitize($query);
        // F-P-10-15: investigation reasons travel in the 'reason' query
        // key (Log3InvestigationGate fallback) and must never be stored
        // verbatim in the audit URI.
        if (array_key_exists('reason', $query)) {
            $query['reason'] = self::REDACTED;
        }
        return $path . '?' . http_build_query($query);
    }

    private function resolveAction(string $path): string
    {
        // api/v2/{secure_path}/user/update → user.update
        $path = preg_replace('#^api/v[12]/[^/]+/#', '', $path);
        // gift-card/create-template → gift_card.create_template
        $path = str_replace('-', '_', $path);
        // user/update → user.update, server/manage/sort → server_manage.sort
        $segments = explode('/', $path);
        $method = array_pop($segments);
        $resource = implode('_', $segments);

        return $resource . '.' . $method;
    }
}
