<?php

namespace App\Services\Cert;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * BF-B: present and clean up ACME DNS-01 TXT records from the
 * panel side.
 *
 * The credential used here is the panel's own Cloudflare token
 * (config suzu_endpoint.cloudflare.api_token). It has always lived only in
 * the panel environment; BF-B simply lets the panel finish the
 * whole issuance with it, so no DNS-01 credential of any kind is
 * written into a new node's config or shipped to a node machine.
 */
final class CloudflareDns01Challenge
{
    /** @var array<string, string>|null zone name => zone id, per process */
    private ?array $zoneMap = null;

    /**
     * @param list<string> $publicDohEndpoints DNS-over-HTTPS JSON
     *        endpoints used for the phase-B public-view check in
     *        waitVisible(). Two independent operators by default
     *        (Cloudflare 1.1.1.1, Google 8.8.8.8); ALL of them must
     *        serve the digest before the challenge may be answered.
     */
    public function __construct(
        private readonly ?string $token = null,
        private readonly ?string $baseUrl = null,
        private readonly int $pollIntervalSeconds = 5,
        private readonly int $propagationTimeoutSeconds = 120,
        private readonly array $publicDohEndpoints = [
            'https://cloudflare-dns.com/dns-query',
            'https://dns.google/resolve',
        ],
        private readonly int $publicPollInitialSeconds = 2,
        private readonly int $publicPollMaxSeconds = 10,
        private readonly int $publicTimeoutSeconds = 180,
        private readonly int $publicRequestTimeoutSeconds = 10,
    ) {
    }

    private function apiToken(): string
    {
        $token = $this->token ?? (string) config('suzu_endpoint.cloudflare.api_token');
        if ($token === '') {
            throw new AcmeException('Panel Cloudflare API token is not configured; central issuance is unavailable');
        }
        return $token;
    }

    private function base(): string
    {
        return rtrim($this->baseUrl ?? (string) config('suzu_endpoint.cloudflare.base_url'), '/');
    }

    /**
     * Create the _acme-challenge TXT record for $domain carrying
     * $digest. Returns the Cloudflare record id for cleanup.
     */
    public function present(string $domain, string $digest): string
    {
        $zoneId = $this->zoneIdFor($domain);
        if ($zoneId === null) {
            throw new AcmeException('No Cloudflare zone on the panel account matches ' . $domain);
        }
        $response = $this->request()->post("/zones/{$zoneId}/dns_records", [
            'type' => 'TXT',
            'name' => '_acme-challenge.' . $domain,
            'content' => $digest,
            'ttl' => 60,
        ]);
        if (!$response->successful() || $response->json('success') !== true) {
            throw new AcmeException(
                'Cloudflare TXT create failed for _acme-challenge.' . $domain
                . ' (HTTP ' . $response->status() . ')'
            );
        }
        $recordId = (string) $response->json('result.id', '');
        if ($recordId === '') {
            throw new AcmeException('Cloudflare TXT create returned no record id for ' . $domain);
        }
        return $recordId;
    }

    /**
     * Wait until the presented TXT record is safe to answer against.
     *
     * Two phases, both mandatory (F-BFB-3):
     *
     *  A. Cloudflare API readback — the record exists in the zone.
     *     This alone is NOT sufficient: the API view is instant,
     *     while Cloudflare's authoritative anycast layer converges
     *     slowly and unevenly (measured 2026-12-13 staging runs:
     *     a fresh TXT first appeared at the authoritative NS after
     *     ~+3.4s, stale values lingered >=15s after deletion, and
     *     adjacent queries in the same second flipped between
     *     old/new/empty). LE validators saw NXDOMAIN three times
     *     while the API already showed the record.
     *
     *  B. Public-view confirmation — independent public resolvers
     *     must serve the digest before the challenge is answered.
     *     The gate is ALL configured sources (2-of-2 by default):
     *     LE validates from multiple vantage points, and a
     *     single-source view is exactly the half-converged state
     *     that failed. Only when every public source serves the
     *     exact digest does this method return.
     *
     * Either phase timing out throws AcmeException; the caller's
     * cleanup then deletes the TXT record and no certificate
     * state is touched (failure-safe).
     */
    public function waitVisible(string $domain, string $digest): void
    {
        $this->waitVisibleInCloudflareApi($domain, $digest);
        $this->waitVisibleInPublicResolvers($domain, $digest);
    }

    /** Phase A: poll the Cloudflare API until the TXT record reads back with the expected digest. */
    private function waitVisibleInCloudflareApi(string $domain, string $digest): void
    {
        $zoneId = $this->zoneIdFor($domain);
        if ($zoneId === null) {
            throw new AcmeException('No Cloudflare zone on the panel account matches ' . $domain);
        }
        $deadline = time() + max(0, $this->propagationTimeoutSeconds);
        do {
            $response = $this->request()->get("/zones/{$zoneId}/dns_records", [
                'type' => 'TXT',
                'name' => '_acme-challenge.' . $domain,
            ]);
            if ($response->successful() && $response->json('success') === true) {
                foreach ((array) $response->json('result', []) as $record) {
                    $content = trim((string) ($record['content'] ?? ''), '"');
                    if ($content === $digest) {
                        return;
                    }
                }
            }
            // F-P-17-20: the interval is floored at 1s — a
            // misconfigured 0 must not turn this loop into a
            // tight request flood against the Cloudflare API.
            sleep(max(1, $this->pollIntervalSeconds));
        } while (time() <= $deadline);
        throw new AcmeException('DNS-01 TXT record for ' . $domain . ' did not become visible in time');
    }

    /**
     * Phase B: poll public DNS-over-HTTPS resolvers until every
     * configured source serves the TXT digest for
     * _acme-challenge.$domain.
     *
     * Backoff: starts at publicPollInitialSeconds, grows x1.5 up
     * to publicPollMaxSeconds, total budget publicTimeoutSeconds
     * (180s by default — >10x the worst convergence signal seen
     * in the 2026-12-13 staging measurements, yet short enough
     * for a maintenance command; the phase-A budget of 120s is
     * separate, so the worst case is ~300s, far inside ACME
     * authorization lifetimes). A source that errors, times out
     * or answers without the digest simply counts as "not yet
     * visible" and polling continues — never as a pass.
     */
    private function waitVisibleInPublicResolvers(string $domain, string $digest): void
    {
        if ($this->publicDohEndpoints === []) {
            throw new AcmeException(
                'No public DNS resolvers configured; refusing to answer the DNS-01 challenge for '
                . $domain . ' on the Cloudflare API view alone'
            );
        }
        $name = '_acme-challenge.' . $domain;
        $deadline = time() + max(0, $this->publicTimeoutSeconds);
        $interval = max(1, $this->publicPollInitialSeconds);
        $seen = [];
        do {
            $seen = [];
            foreach ($this->publicDohEndpoints as $endpoint) {
                $seen[$endpoint] = $this->publicTxtVisible($endpoint, $name, $digest);
            }
            if (!in_array(false, $seen, true)) {
                return;
            }
            if ($interval > 0) {
                sleep($interval);
            }
            // F-P-17-20: the backoff is floored at 1s as well —
            // ceil(0 x 1.5) staying 0 would tight-loop the public
            // DoH resolvers until the deadline.
            $interval = min(
                max(1, $this->publicPollMaxSeconds),
                max(1, (int) ceil($interval * 1.5))
            );
        } while (time() <= $deadline);
        Log::warning('central cert: TXT not confirmed by public resolvers', [
            'domain' => $domain,
            'seen' => $seen,
        ]);
        throw new AcmeException(
            'DNS-01 TXT record for ' . $domain . ' became visible in the Cloudflare API but was not '
            . 'confirmed by all public resolvers in time (anycast propagation still in flight)'
        );
    }

    /**
     * Does one public DoH source serve $digest as a TXT value for
     * $name right now? TXT data is compared after stripping quotes
     * and whitespace, so single- and multi-string forms and the
     * two providers' quoting habits all compare equal. Any error
     * is "not visible", never an exception.
     */
    private function publicTxtVisible(string $endpoint, string $name, string $digest): bool
    {
        try {
            $response = Http::withHeaders(['Accept' => 'application/dns-json'])
                ->timeout(max(1, $this->publicRequestTimeoutSeconds))
                ->get($endpoint, ['name' => $name, 'type' => 'TXT']);
            if (!$response->successful()) {
                return false;
            }
            foreach ((array) $response->json('Answer', []) as $answer) {
                if ((int) ($answer['type'] ?? 0) !== 16) {
                    continue;
                }
                $value = (string) preg_replace('/[\s"]+/', '', (string) ($answer['data'] ?? ''));
                if ($value === $digest) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return false;
        }
        return false;
    }

    /** Delete a previously presented record. Best-effort: never throws. */
    public function cleanup(string $domain, ?string $recordId): void
    {
        if ($recordId === null || $recordId === '') {
            return;
        }
        try {
            $zoneId = $this->zoneIdFor($domain);
            if ($zoneId === null) {
                return;
            }
            $this->request()->delete("/zones/{$zoneId}/dns_records/{$recordId}");
        } catch (\Throwable $e) {
            Log::warning('central cert: TXT cleanup failed', ['domain' => $domain, 'error' => $e->getMessage()]);
        }
    }

    /** Longest zone name that is a suffix of $domain wins. */
    private function zoneIdFor(string $domain): ?string
    {
        $zones = $this->zoneMap();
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

    /** Zone name => zone id for the whole account, or null on API failure. */
    private function zoneMap(): ?array
    {
        if ($this->zoneMap === null) {
            $map = [];
            $page = 1;
            $totalPages = 1;
            do {
                $response = $this->request()->get('/zones', ['per_page' => 50, 'page' => $page]);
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
            // F-P-17-19: the 20-page cap truncates accounts with
            // more than 1000 zones; say so loudly instead of letting
            // zoneIdFor() report a misleading "no zone matches" for
            // every zone past the cap.
            if ($totalPages > 20) {
                Log::warning('central cert: Cloudflare zone list truncated at the 20-page cap; zones beyond the first 1000 are invisible', ['total_pages' => $totalPages]);
            }
            $this->zoneMap = $map;
        }
        return $this->zoneMap;
    }

    private function request(): PendingRequest
    {
        return Http::withToken($this->apiToken())
            ->acceptJson()
            ->baseUrl($this->base())
            ->timeout((int) config('suzu_endpoint.cloudflare.timeout', 15));
    }
}
