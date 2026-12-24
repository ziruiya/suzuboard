<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * D-P1-03 — mint a per-node Cloudflare API token for node DNS-01.
 *
 * Until this service existed, every new DNS node was seeded by
 * CLONING the credential set carried by the majority of existing
 * nodes: one Cloudflare token, able to edit DNS for the fleet's
 * zones, copied into dozens of node configs and shipped to every
 * node agent. One compromised node meant the whole fleet's DNS.
 *
 * Now the panel mints a fresh token per node at provisioning time:
 *   - scoped to Zone DNS Write on the ONE zone the node's domain
 *     belongs to (Cloudflare cannot scope below zone level — see
 *     the batch review package for the residual-risk statement);
 *   - named after the node domain, so a leaked token identifies
 *     its node and can be revoked on its own, without touching
 *     any other node's renewals;
 *   - created with a dedicated minter credential that lives only
 *     in the panel's environment (SUZU_CF_MINTER_TOKEN) and is
 *     never written into any node config.
 *
 * Failure contract: minting is strictly opt-in and fail-closed.
 * When it is disabled, unconfigured, or the Cloudflare API call
 * fails, this returns null and the caller issues a cert_config
 * WITHOUT dns_env. It never falls back to cloning another node's
 * credential. A node with an incomplete cert_config is blocked by
 * the existing delivery verification (MachineFulfillmentService)
 * until ops seeds it — the same state new nodes were in before
 * the SB-ER-010 clone was introduced.
 */
final class CloudflareNodeTokenService
{
    /** @var array<string, string>|null zone name => zone id, per process */
    private ?array $zoneMap = null;

    private ?string $dnsWriteGroupId = null;

    private bool $dnsWriteGroupResolved = false;

    /**
     * A fresh per-node DNS-01 token for $domain, or null when
     * minting is unavailable for any reason.
     */
    public function mintForDomain(string $domain): ?string
    {
        $config = (array) config('suzu_endpoint.cloudflare.node_token', []);
        if (empty($config['minting_enabled'])) {
            return null;
        }
        $minter = (string) ($config['minter_token'] ?? '');
        $accountId = (string) ($config['account_id'] ?? '');
        if ($minter === '' || $accountId === '') {
            Log::warning('cf node token: minting enabled but minter token or account id is not configured');
            return null;
        }

        try {
            $zoneIds = [];
            $ownZoneId = $this->zoneIdFor($domain, $minter);
            if ($ownZoneId !== null) {
                $zoneIds[] = $ownZoneId;
            }
            // F-P-17-25: NO fleet-zone fallback. A domain that does
            // not resolve to its own zone (e.g. a placeholder IP for
            // an unbound node) gets NO token — minting one scoped to
            // the operator's fleet zone set would hand a placeholder
            // node write access to many zones, violating the
            // one-zone least-privilege contract in the header above.
            // Fail closed: the caller issues a config without dns_env.
            if ($zoneIds === []) {
                Log::warning('cf node token: no zone matches domain', ['domain' => $domain]);
                return null;
            }
            $groupId = $this->dnsWriteGroupId($minter, $accountId);
            if ($groupId === null) {
                Log::warning('cf node token: DNS Write permission group not found on account');
                return null;
            }
            $resources = [];
            foreach ($zoneIds as $zoneId) {
                $resources["com.cloudflare.api.account.zone.{$zoneId}"] = '*';
            }
            $prefix = (string) ($config['name_prefix'] ?? 'node-');
            $response = $this->request($minter)->post("/accounts/{$accountId}/tokens", [
                // The random suffix keeps token names unique per
                // issuance even when two nodes share a placeholder
                // domain within the same second.
                'name' => $prefix . $domain . '-' . now()->format('YmdHis')
                    . '-' . Str::lower(Str::random(6)),
                // F-P-17-26: every minted token carries an expiry.
                // A retired node's token must not stay valid
                // forever on manual revocation alone; the default
                // lifetime is one year (config token_ttl_days),
                // after which the node simply re-mints on its next
                // provisioning/renewal pass.
                'expires_on' => now()->addDays(max(1, (int) ($config['token_ttl_days'] ?? 365)))->toIso8601String(),
                'policies' => [[
                    'effect' => 'allow',
                    'resources' => $resources,
                    'permission_groups' => [['id' => $groupId]],
                ]],
            ]);
            if (!$response->successful() || $response->json('success') !== true) {
                Log::warning('cf node token: create failed', [
                    'domain' => $domain,
                    'status' => $response->status(),
                ]);
                return null;
            }
            $token = $response->json('result.value');
            return is_string($token) && $token !== '' ? $token : null;
        } catch (\Throwable $e) {
            Log::warning('cf node token: minting error', ['domain' => $domain, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /** Zone name => zone id for the whole account, or null on API failure. */
    private function zoneMap(string $minter): ?array
    {
        if ($this->zoneMap === null) {
            $map = [];
            $page = 1;
            $totalPages = 1;
            do {
                $response = $this->request($minter)->get('/zones', ['per_page' => 50, 'page' => $page]);
                if (!$response->successful() || $response->json('success') !== true) {
                    return null;
                }
                foreach ((array) $response->json('result', []) as $zone) {
                    if (!empty($zone['name']) && !empty($zone['id'])) {
                        $map[strtolower((string) $zone['name'])] = (string) $zone['id'];
                    }
                }
                $totalPages = (int) $response->json('result_info.total_pages', 1);
                $page++;
            } while ($page <= $totalPages && $page <= 20);
            // F-P-17-27: same 20-page cap as the DNS-01 challenge
            // service — past 1000 zones the map is silently
            // incomplete, so log the truncation instead of letting
            // later zones fall into the "no zone matches" path.
            if ($totalPages > 20) {
                Log::warning('cf node token: Cloudflare zone list truncated at the 20-page cap; zones beyond the first 1000 are invisible', ['total_pages' => $totalPages]);
            }
            $this->zoneMap = $map;
        }
        return $this->zoneMap;
    }

    /** Longest zone name that is a suffix of $domain wins. */
    private function zoneIdFor(string $domain, string $minter): ?string
    {
        $zones = $this->zoneMap($minter);
        if ($zones === null) {
            return null;
        }
        $domain = strtolower($domain);
        $best = null;
        foreach ($zones as $name => $id) {
            if (($domain === $name || str_ends_with($domain, '.' . $name))
                && ($best === null || strlen($name) > strlen($best))) {
                $best = $name;
            }
        }
        return $best !== null ? $zones[$best] : null;
    }

    private function dnsWriteGroupId(string $minter, string $accountId): ?string
    {
        if ($this->dnsWriteGroupResolved) {
            return $this->dnsWriteGroupId;
        }
        $this->dnsWriteGroupResolved = true;
        $response = $this->request($minter)->get("/accounts/{$accountId}/tokens/permission_groups");
        if (!$response->successful() || $response->json('success') !== true) {
            return null;
        }
        foreach ((array) $response->json('result', []) as $group) {
            if (($group['name'] ?? null) === 'DNS Write' && !empty($group['id'])) {
                return $this->dnsWriteGroupId = (string) $group['id'];
            }
        }
        return null;
    }

    private function request(string $token)
    {
        $base = rtrim((string) config('suzu_endpoint.cloudflare.base_url'), '/');
        return Http::withToken($token)
            ->acceptJson()
            ->baseUrl($base)
            ->timeout((int) config('suzu_endpoint.cloudflare.timeout', 15));
    }
}
