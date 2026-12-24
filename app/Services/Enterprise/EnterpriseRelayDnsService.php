<?php

namespace App\Services\Enterprise;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * ENT-R2 DNS driver for the own-relay entry aliases.
 *
 * Deliberately separate from CloudflareEnterpriseDnsService: that one
 * only upserts CNAMEs towards a third-party entry host and requires a
 * configured zone id. The own-relay entries are A records pointing at
 * our two relay machines, created/verified/deleted through the panel's
 * restricted Cloudflare token (SUZU_CF_API_TOKEN; zone resolved by name
 * through the API). Every call is read back by the caller.
 */
class EnterpriseRelayDnsService
{
    private ?string $zoneIdCache = null;

    public function __construct(
        private ?string $token = null,
        private ?string $zoneName = null,
        private string $baseUrl = 'https://api.cloudflare.com/client/v4',
    ) {
        // FIX2-F2: the entry zone is deployment-injected
        // (config enterprise_relay.zone_name / ENTERPRISE_RELAY_ZONE);
        // the repository default is a placeholder (empty).
        $this->zoneName = $zoneName ?? (string) (config('enterprise_relay.zone_name') ?? '');
    }

    private function client()
    {
        // DA-19: read through config (suzu_endpoint.cloudflare.*),
        // never env() at runtime: after config:cache, env() outside
        // config files returns null and every DNS phase would throw
        // a false "not configured" error.
        $token = $this->token ?? (string) config('suzu_endpoint.cloudflare.enterprise_api_token', '');
        if ($token === '') {
            throw new RuntimeException('SUZU_CF_API_TOKEN is not configured; DNS phase cannot run');
        }
        return Http::withToken($token)->baseUrl($this->baseUrl)->acceptJson()->timeout(20);
    }

    public function zoneId(): string
    {
        if ($this->zoneName === '') {
            throw new RuntimeException('ENTERPRISE_RELAY_ZONE is not configured; enterprise relay DNS phase cannot run');
        }
        if ($this->zoneIdCache !== null) {
            return $this->zoneIdCache;
        }
        $response = $this->client()->get('/zones', ['name' => $this->zoneName]);
        $zones = $response->json('result');
        if (!$response->successful() || !is_array($zones) || count($zones) !== 1) {
            throw new RuntimeException('could not resolve exactly one Cloudflare zone named ' . $this->zoneName);
        }
        return $this->zoneIdCache = (string) $zones[0]['id'];
    }

    /** @return array<int, array> ALL records for the name (optionally of one type) */
    public function findRecords(string $name, ?string $type = null): array
    {
        $query = ['name' => $name];
        if ($type !== null) {
            $query['type'] = $type;
        }
        // F-P-19-26: walk ALL pages. The Cloudflare list endpoint
        // truncates to one page by default; a truncated result could
        // slip past findRecord()'s ">1 record = refuse" ambiguity
        // guard and the relay builder's count checks.
        $records = [];
        $page = 1;
        do {
            $response = $this->client()->get("/zones/{$this->zoneId()}/dns_records", $query + ['page' => $page, 'per_page' => 100]);
            $batch = $response->json('result');
            if (!$response->successful() || !is_array($batch)) {
                throw new RuntimeException('Cloudflare record lookup failed for ' . $name);
            }
            $records = array_merge($records, $batch);
            $totalPages = (int) ($response->json('result_info.total_pages') ?? 1);
            $page++;
        } while ($page <= $totalPages);
        return array_values($records);
    }

    /**
     * Single-record lookup that REFUSES ambiguity (GPT R1 M-06: never
     * silently act on "the first record" of a name).
     *
     * @return array|null the DNS record (id/type/name/content/ttl/proxied) or null
     */
    public function findRecord(string $name, ?string $type = null): ?array
    {
        $records = $this->findRecords($name, $type);
        if (count($records) > 1) {
            throw new RuntimeException('Cloudflare lookup for ' . $name . ' returned ' . count($records) . ' records; refusing to pick one');
        }
        return $records[0] ?? null;
    }

    /** @return array|null the record read back by id */
    public function getRecord(string $recordId): ?array
    {
        $response = $this->client()->get("/zones/{$this->zoneId()}/dns_records/{$recordId}");
        $record = $response->json('result');
        if (!$response->successful()) {
            throw new RuntimeException('Cloudflare record readback failed for ' . $recordId);
        }
        return is_array($record) ? $record : null;
    }

    public function createA(string $name, string $ip, int $ttl = 120): array
    {
        $response = $this->client()->post("/zones/{$this->zoneId()}/dns_records", [
            'type' => 'A',
            'name' => $name,
            'content' => $ip,
            'ttl' => $ttl,
            'proxied' => false,
        ]);
        $record = $response->json('result');
        if (!$response->successful() || !is_array($record) || empty($record['id'])) {
            throw new RuntimeException('Cloudflare A record creation failed for ' . $name . ': ' . $response->body());
        }
        return $record;
    }

    public function updateA(string $recordId, string $name, string $ip, int $ttl = 120): array
    {
        $response = $this->client()->put("/zones/{$this->zoneId()}/dns_records/{$recordId}", [
            'type' => 'A',
            'name' => $name,
            'content' => $ip,
            'ttl' => $ttl,
            'proxied' => false,
        ]);
        $record = $response->json('result');
        if (!$response->successful() || !is_array($record) || empty($record['id'])) {
            throw new RuntimeException('Cloudflare A record update failed for ' . $name . ': ' . $response->body());
        }
        return $record;
    }

    public function deleteRecord(string $recordId): void
    {
        $response = $this->client()->delete("/zones/{$this->zoneId()}/dns_records/{$recordId}");
        if (!$response->successful()) {
            throw new RuntimeException('Cloudflare record deletion failed for ' . $recordId . ': ' . $response->body());
        }
    }
}
