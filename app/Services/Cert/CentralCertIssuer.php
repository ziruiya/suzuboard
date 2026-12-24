<?php

namespace App\Services\Cert;

use App\Services\CertCredentialReference;
use Illuminate\Support\Facades\Log;

/**
 * BF-B: panel-central TLS certificate issuance for new nodes.
 *
 * Until this service existed, a new node received a DNS-01
 * credential in its cert_config and its agent ran ACME on the
 * node machine. Now the panel issues the certificate itself:
 *
 *   - the only DNS-01 credential involved is the panel's own
 *     Cloudflare token (CloudflareDns01Challenge), which never
 *     leaves the panel environment;
 *   - the ACME account key is generated and kept on the panel
 *     (storage/app/acme/), never in a node config;
 *   - what reaches the node is exactly one thing: the issued
 *     certificate and its private key, as a cert_mode=content
 *     cert_config delivered over the existing authenticated
 *     node-config channel. The node holds no DNS-01 credential.
 *
 * Failure contract: any failure throws AcmeException and the
 * caller leaves the node's existing cert_config untouched — a
 * node whose renewal fails keeps serving its previous
 * certificate (the agent also falls back to its on-disk copy
 * when no fresh content arrives).
 */
final class CentralCertIssuer
{
    private ?string $accountSidecarPath = null;

    public function __construct(
        private readonly ?AcmeClient $acme = null,
        private readonly ?CloudflareDns01Challenge $dns = null,
        private readonly ?string $accountKeyPath = null,
    ) {
        $this->accountSidecarPath = $accountKeyPath;
    }

    /** Build the production wiring from config (suzu_endpoint.cloudflare.central_cert). */
    public static function fromConfig(): self
    {
        $config = (array) config('suzu_endpoint.cloudflare.central_cert', []);
        $keyPath = (string) ($config['account_key_path'] ?? '');
        if ($keyPath === '') {
            $keyPath = storage_path('app/acme/account.pem');
        }
        $dns = new CloudflareDns01Challenge(
            pollIntervalSeconds: (int) ($config['propagation_poll_seconds'] ?? 5),
            propagationTimeoutSeconds: (int) ($config['propagation_timeout_seconds'] ?? 120),
            publicDohEndpoints: (array) ($config['public_doh_endpoints'] ?? [
                'https://cloudflare-dns.com/dns-query',
                'https://dns.google/resolve',
            ]),
            publicPollInitialSeconds: (int) ($config['public_poll_initial_seconds'] ?? 2),
            publicPollMaxSeconds: (int) ($config['public_poll_max_seconds'] ?? 10),
            publicTimeoutSeconds: (int) ($config['public_timeout_seconds'] ?? 180),
            publicRequestTimeoutSeconds: (int) ($config['public_request_timeout_seconds'] ?? 10),
        );
        $acme = new AcmeClient(
            (string) ($config['acme_directory'] ?? 'https://acme-v02.api.letsencrypt.org/directory'),
            self::loadOrCreateAccountKey($keyPath),
            pollAttempts: (int) ($config['poll_attempts'] ?? 30),
            pollIntervalSeconds: (int) ($config['poll_interval_seconds'] ?? 2),
        );
        $sidecar = self::readSidecar($keyPath);
        $acme->setAccountUrl($sidecar['account_url'] ?? null);
        return new self($acme, $dns, $keyPath);
    }

    /**
     * Issue a fresh certificate for $domain.
     *
     * @return array{cert_content: string, key_content: string, not_after: int}
     */
    public function issue(string $domain): array
    {
        $domain = strtolower(trim($domain));
        if ($domain === '' || filter_var($domain, FILTER_VALIDATE_IP) !== false) {
            throw new AcmeException('Central issuance needs a DNS name, got: ' . $domain);
        }
        // F-P-17-16: a real DNS-name check at the entry point. The
        // value flows into the CSR openssl.cnf interpolation and the
        // _acme-challenge record name downstream, so newlines,
        // wildcards and malformed/overlong labels are refused here
        // instead of reaching those sinks unchecked.
        if (!self::isValidDnsName($domain)) {
            throw new AcmeException('Central issuance needs a valid DNS name, got: ' . $domain);
        }
        $email = admin_setting('machine_cert_email');
        if (empty($email)) {
            // Same metadata fallback as CertCredentialReference:
            // the ACME account contact is public metadata.
            $email = CertCredentialReference::majorityEmail() ?? null;
        }
        if (empty($email)) {
            throw new AcmeException('No ACME account email available (machine_cert_email is unset)');
        }
        $acme = $this->acme ?? throw new AcmeException('CentralCertIssuer was not wired with an ACME client');
        $dns = $this->dns ?? throw new AcmeException('CentralCertIssuer was not wired with a DNS-01 presenter');

        $recordId = null;
        try {
            $result = $acme->issue(
                $domain,
                (string) $email,
                function (string $challengeDomain, string $digest) use ($dns, &$recordId): void {
                    $recordId = $dns->present($challengeDomain, $digest);
                    $dns->waitVisible($challengeDomain, $digest);
                },
                function () use ($dns, $domain, &$recordId): void {
                    $dns->cleanup($domain, $recordId);
                },
            );
        } catch (AcmeException $e) {
            Log::warning('central cert: issuance failed', ['domain' => $domain, 'error' => $e->getMessage()]);
            throw $e;
        }
        $this->persistAccountUrl($acme->accountUrl());
        Log::info('central cert: issued', ['domain' => $domain, 'not_after' => $result['not_after']]);
        return $result;
    }

    /** Strict DNS name: dot-separated labels of [a-z0-9-], no leading/trailing hyphen per label, total <= 253. */
    private static function isValidDnsName(string $domain): bool
    {
        if (strlen($domain) > 253 || !str_contains($domain, '.')) {
            return false;
        }
        foreach (explode('.', $domain) as $label) {
            if ($label === '' || strlen($label) > 63
                || !preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\z/', $label)) {
                return false;
            }
        }
        return true;
    }

    /** The ACME account key: load it, or generate it once on the panel (0600). */
    private static function loadOrCreateAccountKey(string $path): string
    {
        // F-P-17-15: the exists-check and the create are one atomic
        // sequence under an exclusive lock on a sibling lock file.
        // Without it, two processes first-issuing concurrently each
        // generate a key and the later write silently overwrites the
        // key the earlier process may already have registered an
        // ACME account with, desynchronising disk from account.
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new AcmeException('Cannot create the central-cert storage directory: ' . $dir);
        }
        $lockHandle = @fopen($path . '.lock', 'c');
        if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
            throw new AcmeException('Cannot lock the central-cert account key store');
        }
        try {
            if (is_file($path)) {
                $pem = file_get_contents($path);
                if (is_string($pem) && $pem !== '') {
                    return $pem;
                }
            }
            $key = openssl_pkey_new([
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'curve_name' => 'prime256v1',
            ]);
            if ($key === false || !openssl_pkey_export($key, $pem)) {
                throw new AcmeException('Failed to generate the ACME account key');
            }
            // F-P-17-14: never let the private key exist at umask
            // permissions. Write to a temp file in the same directory,
            // chmod 0600 BEFORE the key bytes land, verify chmod did not
            // fail silently, then rename atomically into place.
            $tmp = tempnam($dir, '.acme-key-');
            if ($tmp === false) {
                throw new AcmeException('Failed to allocate a temp file for the ACME account key');
            }
            try {
                if (!chmod($tmp, 0600)) {
                    throw new AcmeException('Failed to restrict permissions on the ACME account key file');
                }
                if (file_put_contents($tmp, $pem, LOCK_EX) === false) {
                    throw new AcmeException('Failed to persist the ACME account key');
                }
                if (!rename($tmp, $path)) {
                    throw new AcmeException('Failed to persist the ACME account key');
                }
                if (!chmod($path, 0600)) {
                    throw new AcmeException('Failed to restrict permissions on the ACME account key file');
                }
            } finally {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
            return $pem;
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /** @return array<string, mixed> */
    private static function readSidecar(string $keyPath): array
    {
        $path = $keyPath . '.json';
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }

    private function persistAccountUrl(?string $accountUrl): void
    {
        if ($this->accountSidecarPath === null || $accountUrl === null || $accountUrl === '') {
            return;
        }
        $path = $this->accountSidecarPath . '.json';
        $current = self::readSidecar($this->accountSidecarPath);
        if (($current['account_url'] ?? null) === $accountUrl) {
            return;
        }
        // F-P-17-17: a failed sidecar write must not be silent —
        // losing account_url forces a fresh ACME account
        // registration on the next run (Let's Encrypt rate limits),
        // so the failure is logged where operators will see it.
        if (@file_put_contents($path, json_encode(['account_url' => $accountUrl]), LOCK_EX) === false) {
            Log::warning('central cert: failed to persist account url sidecar', ['path' => $path]);
            return;
        }
        @chmod($path, 0600);
    }
}
