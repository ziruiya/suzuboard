<?php

namespace App\Services\Enterprise;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Default DNS driver. When SUZU_CF_API_TOKEN is configured it upserts the
 * alias as a DNS-only CNAME in Cloudflare (TTL 120, matching the endpoint
 * contract doctrine). Without a token it records the intent and reports
 * "pending" so the caller can raise an ops alert instead of pretending the
 * name resolves.
 */
class CloudflareEnterpriseDnsService implements EnterpriseDnsService
{
    public function ensureAlias(string $alias, string $targetHost): bool
    {
        // DA-19: read through config (suzu_endpoint.cloudflare.*),
        // never env() at runtime: after config:cache, env() outside
        // config files returns null and this service would silently
        // stay on the "pending" branch forever.
        $token = (string) (config('suzu_endpoint.cloudflare.enterprise_api_token') ?: '');
        $zoneId = (string) (config('suzu_endpoint.cloudflare.enterprise_zone_id') ?: '');
        if ($token === '' || $zoneId === '') {
            Log::info('enterprise dns alias pending (no CF token configured)', [
                'alias' => $alias,
                'target' => $targetHost,
            ]);
            return false;
        }
        try {
            $client = Http::withToken($token)->timeout(15);
            $existing = $client->get("https://api.cloudflare.com/client/v4/zones/{$zoneId}/dns_records", [
                'name' => $alias,
            ]);
            // F-P-18-15: a failed GET (auth/network) is an error, not an
            // empty zone — treating it as "no record" would mask the real
            // failure behind a duplicate-create attempt.
            if (!$existing->successful()) {
                Log::warning('enterprise dns alias lookup failed', ['alias' => $alias, 'status' => $existing->status()]);
                return false;
            }
            $records = $existing->json('result') ?? [];
            $payload = [
                'type' => 'CNAME',
                'name' => $alias,
                'content' => $targetHost,
                'ttl' => 120,
                'proxied' => false,
            ];
            // F-P-18-15: only an existing CNAME may be overwritten. Other
            // record types under the same name are left untouched and the
            // conflict is surfaced instead of silently rewriting e.g. an
            // A record into a CNAME.
            $cname = collect($records)->firstWhere('type', 'CNAME');
            if ($records && !$cname) {
                Log::warning('enterprise dns alias conflicts with a non-CNAME record', ['alias' => $alias]);
                return false;
            }
            if ($cname) {
                $id = $cname['id'];
                $resp = $client->put("https://api.cloudflare.com/client/v4/zones/{$zoneId}/dns_records/{$id}", $payload);
            } else {
                $resp = $client->post("https://api.cloudflare.com/client/v4/zones/{$zoneId}/dns_records", $payload);
            }
            return (bool) $resp->json('success');
        } catch (\Throwable $e) {
            Log::warning('enterprise dns alias upsert failed', ['alias' => $alias, 'error' => $e->getMessage()]);
            return false;
        }
    }
}
