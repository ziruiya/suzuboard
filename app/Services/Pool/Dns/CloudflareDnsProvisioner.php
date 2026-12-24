<?php

namespace App\Services\Pool\Dns;

use App\Models\PoolLabel;
use App\Models\PoolParentDomain;
use App\Services\Pool\DnsProvisioner;
use RuntimeException;

/**
 * Production per-label DNS provisioner for Cloudflare-hosted parent
 * domains (S5 seat-2, 2026-12-19; implements the S2 DnsProvisioner
 * boundary).
 *
 * One individual CNAME per label (verdict 2.2: no wildcard DNS;
 * unregistered labels must stay unanswered). The record reference
 * returned by createRecord() is the Cloudflare record id, stored on
 * the label as dns_record_ref and used by deleteRecord().
 *
 * Credentials: the Cloudflare API token is read from the constructor
 * argument, config('pool.dns.cloudflare.api_token') or the
 * POOL_CF_API_TOKEN env var — never hard-coded, never logged.
 * The CNAME target (pool Pull Zone edge name) likewise comes from
 * config('pool.dns.target') / POOL_DNS_TARGET. The zone id is taken
 * from config('pool.dns.cloudflare.zones') when mapped, otherwise
 * resolved once through GET /zones?name=<domain>.
 *
 * The HTTP transport is injectable so unit tests can run against a
 * fake transport with fictitious data and no network or credential.
 */
final class CloudflareDnsProvisioner implements DnsProvisioner
{
    private const API_BASE = 'https://api.cloudflare.com/client/v4';

    /** @var callable(string, string, ?array, string): array */
    private $transport;

    /** @var array<string, string> zone id cache, keyed by parent domain (F-P-28-01) */
    private array $zoneIdCache = [];

    public function __construct(
        ?callable $transport = null,
        private readonly ?string $apiToken = null,
        private readonly ?string $target = null,
        private readonly ?string $zoneId = null,
    ) {
        $this->transport = $transport ?? self::curlTransport();
    }

    public function createRecord(PoolParentDomain $domain, string $label): string
    {
        $fqdn = $label . '.' . $domain->domain;
        $zoneId = $this->zoneIdFor($domain->domain);
        $target = $this->target();

        // Idempotent: an existing record for this label is reused when
        // it already matches the full creation spec (type/name/content
        // AND proxied/ttl — F-P-28-04: a record drifted to proxied=true
        // or another ttl must not be silently reused).
        $reused = $this->findReusableRecord($zoneId, $fqdn, $target);
        if ($reused !== null) {
            return $reused;
        }

        try {
            $created = $this->request('POST', "/zones/{$zoneId}/dns_records", [
                'type' => 'CNAME',
                'name' => $fqdn,
                'content' => $target,
                'proxied' => false,
                'ttl' => 60,
            ]);
        } catch (RuntimeException $e) {
            // F-P-28-02: check-then-act race — a concurrent mint of the
            // same label may have created the record between our GET
            // and POST. Cloudflare answers with a duplicate-record
            // error (code 81057); re-read and reuse the winner's record
            // when it matches the spec instead of failing the batch.
            if (!str_contains($e->getMessage(), '81057') && !str_contains($e->getMessage(), 'already exists')) {
                throw $e;
            }
            $reused = $this->findReusableRecord($zoneId, $fqdn, $target);
            if ($reused === null) {
                throw $e;
            }
            return $reused;
        }
        $id = $created['id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new RuntimeException("CloudflareDnsProvisioner: create for {$fqdn} returned no record id");
        }
        return $id;
    }

    public function deleteRecord(PoolLabel $label): void
    {
        $ref = (string) ($label->dns_record_ref ?? '');
        if ($ref === '' || str_starts_with($ref, 'null-dns:')) {
            return; // Nothing external was ever created for this label.
        }
        $domain = $label->parentDomain;
        if ($domain === null) {
            throw new RuntimeException('CloudflareDnsProvisioner: label has no parent domain loaded');
        }
        // F-P-28-03: the stored ref becomes a URL path segment; a
        // poisoned ref (containing /, ?, .. etc.) could redirect the
        // DELETE at another record in the zone. Cloudflare record ids
        // are opaque alphanumeric tokens — refuse anything else.
        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $ref) !== 1) {
            throw new RuntimeException('CloudflareDnsProvisioner: label has a malformed dns_record_ref; refusing to build a DELETE path from it');
        }
        $zoneId = $this->zoneIdFor($domain->domain);
        $this->request('DELETE', "/zones/{$zoneId}/dns_records/" . urlencode($ref), null, allowMissing: true);
    }

    /**
     * The id of an existing CNAME for $fqdn when it matches the full
     * creation spec, null when no such record exists. A same-name
     * CNAME whose content/proxied/ttl drifted from the spec is a
     * hard error, never a silent reuse (F-P-28-04).
     */
    private function findReusableRecord(string $zoneId, string $fqdn, string $target): ?string
    {
        $existing = $this->request('GET', "/zones/{$zoneId}/dns_records?name=" . urlencode($fqdn));
        foreach ($existing as $record) {
            if (($record['type'] ?? null) === 'CNAME' && ($record['name'] ?? null) === $fqdn) {
                if (($record['content'] ?? null) !== $target
                    || ($record['proxied'] ?? false) !== false
                    || (int) ($record['ttl'] ?? 60) !== 60) {
                    throw new RuntimeException("CloudflareDnsProvisioner: {$fqdn} exists with unexpected target/proxied/ttl");
                }
                return (string) $record['id'];
            }
        }
        return null;
    }

    private static function configValue(string $key): mixed
    {
        if (!function_exists('config')) {
            return null;
        }
        try {
            return config($key);
        } catch (\Throwable) {
            return null; // No application instance (unit tests): env/constructor only.
        }
    }

    private function target(): string
    {
        $target = $this->target;
        if ($target === null) {
            $target = self::configValue('pool.dns.target');
        }
        $target ??= getenv('POOL_DNS_TARGET') ?: null;
        if (!is_string($target) || $target === '') {
            throw new RuntimeException('CloudflareDnsProvisioner: pool DNS target not configured (pool.dns.target / POOL_DNS_TARGET)');
        }
        return $target;
    }

    private function token(): string
    {
        $token = $this->apiToken;
        if ($token === null) {
            $token = self::configValue('pool.dns.cloudflare.api_token');
        }
        $token ??= getenv('POOL_CF_API_TOKEN') ?: null;
        if (!is_string($token) || $token === '') {
            throw new RuntimeException('CloudflareDnsProvisioner: API token not configured (pool.dns.cloudflare.api_token / POOL_CF_API_TOKEN)');
        }
        return $token;
    }

    private function zoneIdFor(string $domain): string
    {
        if ($this->zoneId !== null) {
            return $this->zoneId;
        }
        // F-P-28-01: the cache is keyed by the requested domain — a
        // single-value cache returned the first domain's zone id for
        // every later domain when one provisioner instance was reused
        // across domains (ReplenishmentService::evaluateAll does this).
        if (isset($this->zoneIdCache[$domain])) {
            return $this->zoneIdCache[$domain];
        }
        {
            $mapped = self::configValue("pool.dns.cloudflare.zones.{$domain}");
            if (is_string($mapped) && $mapped !== '') {
                return $this->zoneIdCache[$domain] = $mapped;
            }
        }
        $zones = $this->request('GET', '/zones?name=' . urlencode($domain));
        foreach ($zones as $zone) {
            if (($zone['name'] ?? null) === $domain && isset($zone['id'])) {
                return $this->zoneIdCache[$domain] = (string) $zone['id'];
            }
        }
        throw new RuntimeException("CloudflareDnsProvisioner: zone not found for {$domain}");
    }

    /**
     * @return array<int|string, mixed> the decoded `result` payload
     */
    private function request(string $method, string $path, ?array $body = null, bool $allowMissing = false): array
    {
        [$status, $json] = ($this->transport)($method, self::API_BASE . $path, $body, $this->token());
        if ($allowMissing && $status === 404) {
            return [];
        }
        if ($status >= 400 || ($json['success'] ?? false) !== true) {
            $errors = json_encode($json['errors'] ?? $json, JSON_UNESCAPED_SLASHES);
            throw new RuntimeException("CloudflareDnsProvisioner: {$method} {$path} failed (HTTP {$status}): {$errors}");
        }
        $result = $json['result'] ?? [];
        return is_array($result) ? $result : [$result];
    }

    /** @return callable(string, string, ?array, string): array */
    private static function curlTransport(): callable
    {
        return static function (string $method, string $url, ?array $body, string $token): array {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $token,
                    'Content-Type: application/json',
                ],
            ]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
            }
            $raw = curl_exec($ch);
            if ($raw === false) {
                throw new RuntimeException('CloudflareDnsProvisioner: curl error: ' . curl_error($ch));
            }
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            $json = json_decode((string) $raw, true);
            return [$status, is_array($json) ? $json : []];
        };
    }
}
