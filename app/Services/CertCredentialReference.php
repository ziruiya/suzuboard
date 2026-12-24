<?php

namespace App\Services;

use App\Models\Server;

/**
 * How a new node's DNS-01 cert_config gets its credential.
 *
 * History: up to SB-ER-010 the fleet's shared credential set was
 * cloned from the majority of existing nodes into every new node
 * (CertCredentialReference::majority) — one Cloudflare token able
 * to edit DNS for the fleet's zones, copied into dozens of node
 * configs. D-P1-03 ends that: credentials are never cloned.
 *
 * Current model:
 *   - CloudflareNodeTokenService mints a fresh token per node,
 *     scoped to that node's zone, named after the node, revocable
 *     on its own. That token — and only that token — goes into
 *     the node's dns_env.
 *   - When minting is unavailable the config is issued WITHOUT
 *     dns_env (it cannot be invented and must not be borrowed);
 *     the existing delivery verification refuses to deliver a
 *     node whose credential set is incomplete until ops seeds it,
 *     exactly as before the clone existed.
 *   - majority() survives for two non-credential purposes only:
 *     the ACME account email (public metadata, not a secret) as a
 *     fallback when machine_cert_email is unset, and the closeout
 *     inventory of nodes still carrying a shared token. Its
 *     dns_env return value must never be written into a node
 *     config again.
 *
 * BF-B adds the end state for new nodes: when central issuance is
 * enabled (config suzu_endpoint.cloudflare.central_cert.enabled),
 * newNodeCertConfig() returns a centrally managed content-mode
 * config that carries NO DNS-01 credential in any form — the
 * panel issues the certificate itself (App\Services\Cert) and
 * delivers cert+key as cert_content/key_content. The legacy
 * dnsCertConfig() path is untouched for when the switch is off,
 * and existing nodes keep whatever flow they already have.
 */
class CertCredentialReference
{
    /**
     * The majority credential set among existing nodes with a
     * complete cert_config, or null when no node carries one.
     *
     * @deprecated D-P1-03: metadata reference only (email fallback
     * and closeout inventory). Never seed a node from its dns_env.
     *
     * @return array{dns_provider: string, email: string}|null
     */
    public static function majority(): ?array
    {
        // F-P-17-24: stream the node rows in chunks instead of
        // loading the whole fleet into memory, and never feed
        // md5() a failed json_encode(): a dns_env containing
        // invalid UTF-8 makes json_encode() return false, which
        // used to fatal the whole email-fallback path on one bad
        // row. serialize() is binary-safe and groups identically.
        $groups = [];
        Server::whereNotNull('cert_config')->chunkById(500, function ($servers) use (&$groups) {
            foreach ($servers as $server) {
                $cert = $server->cert_config;
                if (!is_array($cert) || empty($cert['dns_env']) || !is_array($cert['dns_env'])
                    || empty($cert['dns_provider']) || empty($cert['email'])) {
                    continue;
                }
                $encoded = json_encode($cert['dns_env']);
                $key = md5($encoded === false ? serialize($cert['dns_env']) : $encoded);
                $groups[$key] ??= ['count' => 0, 'server_id' => 0, 'cert' => null];
                $groups[$key]['count']++;
                if ((int) $server->id > $groups[$key]['server_id']) {
                    $groups[$key]['server_id'] = (int) $server->id;
                    $groups[$key]['cert'] = $cert;
                }
            }
        });
        if (!$groups) {
            return null;
        }
        uasort($groups, fn($a, $b) => ($b['count'] <=> $a['count']) ?: ($b['server_id'] <=> $a['server_id']));
        $cert = reset($groups)['cert'];
        // F-P-17-22: code-level isolation — the majority credential
        // itself (dns_env) is NEVER returned to any caller. Grouping
        // above only hashes dns_env to find the majority set; callers
        // get public metadata (provider + email) only.
        return [
            'dns_provider' => $cert['dns_provider'],
            'email' => $cert['email'],
        ];
    }

    /** The majority fleet contact email (public metadata), or null. */
    public static function majorityEmail(): ?string
    {
        $email = self::majority()['email'] ?? null;
        return is_string($email) && $email !== '' ? $email : null;
    }

    /**
     * A production-shaped DNS-01 cert_config for $domain.
     *
     * dns_env, when present, is a token minted for this node alone
     * (D-P1-03). It is absent whenever minting is unavailable —
     * never cloned from another node.
     */
    public static function dnsCertConfig(string $domain): array
    {
        $config = ['cert_mode' => 'dns', 'domain' => $domain];
        $config['dns_provider'] = 'cloudflare';

        $email = admin_setting('machine_cert_email');
        if (empty($email)) {
            // The ACME account email is metadata, not a credential:
            // borrowing the fleet's usual contact address is safe
            // and keeps the issued shape identical to production.
            $email = self::majorityEmail() ?? null;
        }
        if (!empty($email)) {
            $config['email'] = $email;
        }

        $token = app(CloudflareNodeTokenService::class)->mintForDomain($domain);
        if ($token !== null) {
            $config['dns_env'] = ['CLOUDFLARE_DNS_API_TOKEN' => $token];
        }
        return $config;
    }

    /** True when a cert_config carries a complete DNS-01 credential set. */
    public static function isComplete(?array $cert): bool
    {
        if (self::isCentrallyManaged($cert)) {
            // BF-B: a centrally managed node is "complete" when it
            // can serve a certificate without any DNS-01 credential:
            // either the panel has issued it a usable one (content
            // mode), or it is an IP-literal node whose agent
            // self-issues via HTTP-01 (http mode — no credential is
            // involved in that flow at all).
            if (($cert['cert_mode'] ?? null) === 'http') {
                return !empty($cert['domain']);
            }
            return self::centralContentUsable($cert);
        }
        return is_array($cert)
            && !empty($cert['dns_provider'])
            && !empty($cert['dns_env']) && is_array($cert['dns_env'])
            && !empty($cert['email']);
    }

    /** Whether the BF-B central-issuance flow is switched on for new nodes. */
    public static function centralIssuanceEnabled(): bool
    {
        return (bool) config('suzu_endpoint.cloudflare.central_cert.enabled', false);
    }

    /**
     * The cert_config every NEW node is created with. With central
     * issuance enabled this is the BF-B centrally managed shape —
     * no dns_provider, no dns_env, no credential of any kind; with
     * it disabled the legacy D-P1-03 shape is returned unchanged.
     */
    public static function newNodeCertConfig(string $domain): array
    {
        return self::centralIssuanceEnabled()
            ? self::centralCertConfig($domain)
            : self::dnsCertConfig($domain);
    }

    /**
     * A centrally managed cert_config for $domain (BF-B).
     *
     * Named domain: content mode. The certificate itself is issued
     * later by App\Services\Cert\CentralCertIssuer (driven by the
     * certs:central-maintain command) and merged in as
     * cert_content/key_content; until then the config intentionally
     * carries no certificate and isComplete() reports false, so the
     * delivery gate parks the node exactly as it did for an
     * unseeded DNS-01 credential set.
     *
     * IP literal: DNS-01 cannot validate an IP and the panel cannot
     * answer HTTP-01 for an address it does not own, so there is
     * nothing the centre can issue. The config is http mode — the
     * agent self-issues the short-lived IP certificate via HTTP-01,
     * exactly what it already does today when a dns config carries
     * an IP (SB-ER-010 agent half). No DNS-01 credential exists in
     * this flow either, which is the property BF-B exists to keep.
     */
    public static function centralCertConfig(string $domain): array
    {
        if (filter_var($domain, FILTER_VALIDATE_IP) !== false) {
            return [
                'cert_mode' => 'http',
                'domain' => $domain,
                'managed_by' => 'central',
            ];
        }
        $config = [
            'cert_mode' => 'content',
            'domain' => $domain,
            'managed_by' => 'central',
        ];
        $email = admin_setting('machine_cert_email');
        if (empty($email)) {
            $email = self::majorityEmail() ?? null;
        }
        if (!empty($email)) {
            $config['email'] = $email;
        }
        return $config;
    }

    /** True when $cert is a BF-B centrally managed config (content or http mode). */
    public static function isCentrallyManaged(?array $cert): bool
    {
        return is_array($cert)
            && ($cert['managed_by'] ?? null) === 'central'
            && in_array($cert['cert_mode'] ?? null, ['content', 'http'], true);
    }

    /**
     * True when a centrally managed config already carries a
     * usable certificate: cert+key present, a matching pair, and
     * not expired.
     */
    public static function centralContentUsable(?array $cert): bool
    {
        if (!self::isCentrallyManaged($cert)) {
            return false;
        }
        $pem = $cert['cert_content'] ?? null;
        $key = $cert['key_content'] ?? null;
        if (!is_string($pem) || $pem === '' || !is_string($key) || $key === '') {
            return false;
        }
        $expiry = self::centralContentExpiry($cert);
        if ($expiry === null || $expiry <= time()) {
            return false;
        }
        return openssl_x509_check_private_key($pem, $key);
    }

    /** Expiry (unix ts) of the certificate in a central config, or null when absent/unparseable. */
    public static function centralContentExpiry(?array $cert): ?int
    {
        $pem = is_array($cert) ? ($cert['cert_content'] ?? null) : null;
        if (!is_string($pem) || $pem === '') {
            return null;
        }
        $parsed = openssl_x509_parse($pem);
        if ($parsed === false || empty($parsed['validTo_time_t'])) {
            return null;
        }
        return (int) $parsed['validTo_time_t'];
    }

    /** True when the certificate in a central config covers $domain in its SAN list. */
    public static function centralContentCovers(?array $cert, string $domain): bool
    {
        $pem = is_array($cert) ? ($cert['cert_content'] ?? null) : null;
        if (!is_string($pem) || $pem === '') {
            return false;
        }
        $parsed = openssl_x509_parse($pem);
        if ($parsed === false) {
            return false;
        }
        $san = (string) ($parsed['extensions']['subjectAltName'] ?? '');
        // F-P-17-23: exact per-entry SAN comparison (same flaw as
        // F-P-17-10) — substring matching lets a prefix SAN such as
        // DNS:example.com.attacker.example pass for example.com.
        $sanEntries = array_map(fn ($e) => strtolower(trim($e)), explode(',', $san));
        return in_array('dns:' . strtolower($domain), $sanEntries, true);
    }
}
