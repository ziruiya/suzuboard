<?php

namespace App\Services\Cert;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * BF-B: minimal ACME v2 (RFC 8555) client used ONLY by the panel's
 * central certificate issuance. It exists so a new node's TLS
 * certificate can be issued on the panel — where the DNS-01
 * credential already lives — instead of shipping that credential
 * to every node machine for the agent to run ACME itself.
 *
 * Scope is deliberately narrow: one DNS identifier per order,
 * DNS-01 challenge only, ES256 account keys. Challenge
 * presentation is injected as callbacks so this class never sees
 * a DNS provider credential.
 *
 * All HTTP goes through Laravel's Http facade (directory URL is
 * configurable) so tests can fake the ACME server end to end.
 */
final class AcmeClient
{
    private ?array $directory = null;

    private ?string $nonce = null;

    private ?string $accountUrl = null;

    /** @var resource|\OpenSSLAsymmetricKey|null */
    private $accountKey = null;

    private ?array $jwk = null;

    public function __construct(
        private readonly string $directoryUrl,
        private readonly string $accountKeyPem,
        private readonly int $pollAttempts = 30,
        private readonly int $pollIntervalSeconds = 2,
    ) {
        $key = openssl_pkey_get_private($this->accountKeyPem);
        if ($key === false) {
            throw new AcmeException('ACME account key is not a parseable private key');
        }
        // F-P-17-12: the JWK this client builds is ES256-only (crv
        // P-256, 32-byte coordinates, 32-byte signature parts), so
        // the key constraint is enforced HERE, at construction:
        // RSA keys and other EC curves (P-384 / P-521) are rejected
        // up front instead of being silently mislabelled as P-256
        // when jwk()/thumbprint() are first called.
        $details = openssl_pkey_get_details($key);
        if ($details === false || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC) {
            throw new AcmeException('ACME account key must be an EC private key');
        }
        $curve = (string) ($details['ec']['curve_name'] ?? '');
        if (!in_array($curve, ['prime256v1', 'secp256r1'], true)) {
            throw new AcmeException('ACME account key must use the P-256 curve (prime256v1); got curve: ' . ($curve !== '' ? $curve : 'unknown'));
        }
        $this->accountKey = $key;
    }

    public function setAccountUrl(?string $accountUrl): void
    {
        $this->accountUrl = $accountUrl !== null && $accountUrl !== '' ? $accountUrl : null;
    }

    public function accountUrl(): ?string
    {
        return $this->accountUrl;
    }

    /** Register (or re-discover) the ACME account; returns its URL. */
    public function ensureAccount(string $email): string
    {
        if ($this->accountUrl !== null) {
            return $this->accountUrl;
        }
        $response = $this->post($this->directoryEntry('newAccount'), [
            'termsOfServiceAgreed' => true,
            'contact' => ['mailto:' . $email],
        ], useJwk: true);
        if (!in_array($response->status(), [200, 201], true)) {
            throw new AcmeException('ACME newAccount failed with HTTP ' . $response->status());
        }
        $location = $response->header('Location');
        if ($location === null || $location === '') {
            throw new AcmeException('ACME newAccount response carried no Location header');
        }
        return $this->accountUrl = $location;
    }

    /**
     * Issue a certificate for $domain via DNS-01.
     *
     * $presentChallenge receives (domain, TXT digest) and must make
     * the record live (and wait until it is) or throw;
     * $cleanupChallenge runs in a finally block either way.
     *
     * @return array{cert_content: string, key_content: string, not_after: int}
     */
    public function issue(string $domain, string $email, callable $presentChallenge, callable $cleanupChallenge): array
    {
        $this->ensureAccount($email);

        $orderResponse = $this->post($this->directoryEntry('newOrder'), [
            'identifiers' => [['type' => 'dns', 'value' => $domain]],
        ]);
        if ($orderResponse->status() !== 201) {
            throw new AcmeException('ACME newOrder failed with HTTP ' . $orderResponse->status() . ': ' . $orderResponse->body());
        }
        $order = (array) $orderResponse->json();
        $orderUrl = $orderResponse->header('Location');
        $finalizeUrl = (string) ($order['finalize'] ?? '');
        if ($finalizeUrl === '' || empty($order['authorizations'])) {
            throw new AcmeException('ACME order response is missing finalize/authorizations');
        }

        try {
            foreach ((array) $order['authorizations'] as $authzUrl) {
                $this->solveAuthorization((string) $authzUrl, $domain, $presentChallenge);
            }

            [$certKeyPem, $csrDer] = $this->buildCsr($domain);
            $final = $this->post($finalizeUrl, ['csr' => self::b64u($csrDer)]);
            if ($final->status() !== 200) {
                throw new AcmeException('ACME finalize failed with HTTP ' . $final->status() . ': ' . $final->body());
            }
            $order = (array) $final->json();
            $order = $this->pollOrder($order, $orderUrl);
            $certUrl = (string) ($order['certificate'] ?? '');
            if (($order['status'] ?? '') !== 'valid' || $certUrl === '') {
                throw new AcmeException('ACME order did not become valid (status: ' . ($order['status'] ?? 'unknown') . ')');
            }
            $certResponse = $this->post($certUrl, null);
            if ($certResponse->status() !== 200) {
                throw new AcmeException('ACME certificate download failed with HTTP ' . $certResponse->status());
            }
            $certPem = $certResponse->body();
        } finally {
            $cleanupChallenge();
        }

        $parsed = openssl_x509_parse($certPem);
        if ($parsed === false) {
            throw new AcmeException('ACME returned an unparseable certificate');
        }
        $san = (string) ($parsed['extensions']['subjectAltName'] ?? '');
        // F-P-17-10: exact per-entry SAN comparison (case-insensitive,
        // as DNS is) — a substring match lets
        // DNS:example.com.attacker.example "cover" example.com.
        if (!self::sanCoversDomain($san, $domain)) {
            throw new AcmeException('Issued certificate does not cover ' . $domain . ' (SAN: ' . $san . ')');
        }
        if (!openssl_x509_check_private_key($certPem, $certKeyPem)) {
            throw new AcmeException('Issued certificate does not match the generated private key');
        }
        return [
            'cert_content' => $certPem,
            'key_content' => $certKeyPem,
            'not_after' => (int) $parsed['validTo_time_t'],
        ];
    }

    private function solveAuthorization(string $authzUrl, string $domain, callable $presentChallenge): void
    {
        $authz = (array) $this->post($authzUrl, null)->json();
        if (($authz['status'] ?? '') === 'valid') {
            return;
        }
        $challenge = null;
        foreach ((array) ($authz['challenges'] ?? []) as $candidate) {
            if (($candidate['type'] ?? '') === 'dns-01') {
                $challenge = $candidate;
                break;
            }
        }
        if ($challenge === null || empty($challenge['url']) || empty($challenge['token'])) {
            throw new AcmeException('Authorization for ' . $domain . ' offers no dns-01 challenge');
        }
        $keyAuthorization = $challenge['token'] . '.' . $this->thumbprint();
        $digest = self::b64u(hash('sha256', $keyAuthorization, true));
        $presentChallenge($domain, $digest);

        $answer = $this->post((string) $challenge['url'], new \stdClass());
        if ($answer->status() !== 200) {
            throw new AcmeException('ACME challenge answer failed with HTTP ' . $answer->status());
        }
        for ($attempt = 0; $attempt < $this->pollAttempts; $attempt++) {
            $this->sleep();
            $authz = (array) $this->post($authzUrl, null)->json();
            $status = (string) ($authz['status'] ?? '');
            if ($status === 'valid') {
                return;
            }
            if ($status === 'invalid') {
                $detail = self::challengeErrorDetail($authz);
                throw new AcmeException('ACME authorization for ' . $domain . ' became invalid' . ($detail !== '' ? ': ' . $detail : ''));
            }
        }
        throw new AcmeException('ACME authorization for ' . $domain . ' did not validate in time');
    }

    /** @param array<string,mixed> $order */
    private function pollOrder(array $order, ?string $orderUrl): array
    {
        $status = (string) ($order['status'] ?? '');
        if ($status === 'valid' || $orderUrl === null || $orderUrl === '') {
            return $order;
        }
        for ($attempt = 0; $attempt < $this->pollAttempts && $status === 'processing'; $attempt++) {
            $this->sleep();
            $order = (array) $this->post($orderUrl, null)->json();
            $status = (string) ($order['status'] ?? '');
        }
        return $order;
    }

    /** @return array{0: string, 1: string} [private key PEM, CSR DER] */
    /**
     * True when $san (openssl subjectAltName string) contains an
     * entry EXACTLY equal to DNS:$domain — never a substring match.
     */
    public static function sanCoversDomain(string $san, string $domain): bool
    {
        $sanEntries = array_map(fn ($e) => strtolower(trim($e)), explode(',', $san));
        return in_array('dns:' . strtolower($domain), $sanEntries, true);
    }

    /** Strict DNS-name check for values interpolated into openssl.cnf. */
    private static function isValidDnsName(string $domain): bool
    {
        if ($domain === '' || strlen($domain) > 253) {
            return false;
        }
        foreach (explode('.', $domain) as $label) {
            if (!preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/', $label)) {
                return false;
            }
        }
        return str_contains($domain, '.');
    }

    private function buildCsr(string $domain): array
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        if ($key === false) {
            throw new AcmeException('Failed to generate the certificate private key');
        }
        $keyPem = '';
        if (!openssl_pkey_export($key, $keyPem)) {
            throw new AcmeException('Failed to export the certificate private key');
        }
        // F-P-17-11: $domain is interpolated into openssl.cnf below;
        // reject anything that is not a plain DNS name (a newline
        // would inject arbitrary cnf sections/extensions).
        if (!self::isValidDnsName($domain)) {
            throw new AcmeException('Refusing to build a CSR for an invalid domain name');
        }
        // PHP's openssl_csr_new only honours subjectAltName via an
        // openssl.cnf extensions section, so render a minimal one.
        $cnf = tempnam(sys_get_temp_dir(), 'acme-cnf-');
        if ($cnf === false) {
            throw new AcmeException('Failed to allocate a temp file for the CSR config');
        }
        file_put_contents($cnf, "[req]\ndistinguished_name = dn\nreq_extensions = ext\n[dn]\n[ext]\nsubjectAltName = DNS:{$domain}\n");
        try {
            $csr = openssl_csr_new(
                ['commonName' => $domain],
                $key,
                ['config' => $cnf, 'digest_alg' => 'sha256'],
            );
            if ($csr === false) {
                throw new AcmeException('Failed to build the CSR for ' . $domain);
            }
            $csrPem = '';
            if (!openssl_csr_export($csr, $csrPem)) {
                throw new AcmeException('Failed to export the CSR for ' . $domain);
            }
        } finally {
            @unlink($cnf);
        }
        $der = base64_decode(str_replace(
            ['-----BEGIN CERTIFICATE REQUEST-----', '-----END CERTIFICATE REQUEST-----', "\r", "\n", ' '],
            '',
            $csrPem
        ), true);
        if ($der === false || $der === '') {
            throw new AcmeException('Failed to DER-encode the CSR for ' . $domain);
        }
        return [$keyPem, $der];
    }

    private function directoryEntry(string $key): string
    {
        if ($this->directory === null) {
            $response = Http::acceptJson()->timeout(15)->get($this->directoryUrl);
            if (!$response->successful()) {
                throw new AcmeException('ACME directory fetch failed with HTTP ' . $response->status());
            }
            $this->directory = (array) $response->json();
        }
        $url = (string) ($this->directory[$key] ?? '');
        if ($url === '') {
            throw new AcmeException('ACME directory has no ' . $key . ' entry');
        }
        return $url;
    }

    private function freshNonce(): string
    {
        $response = Http::timeout(15)->head($this->directoryEntry('newNonce'));
        $nonce = $response->header('Replay-Nonce');
        if ($nonce === null || $nonce === '') {
            throw new AcmeException('ACME newNonce returned no Replay-Nonce header');
        }
        return $nonce;
    }

    /**
     * One JWS-signed POST. $payload === null means POST-as-GET
     * (empty payload). Retries up to twice on badNonce.
     */
    private function post(string $url, mixed $payload, bool $useJwk = false): Response
    {
        for ($attempt = 0; ; $attempt++) {
            if ($this->nonce === null) {
                $this->nonce = $this->freshNonce();
            }
            $protected = [
                'alg' => 'ES256',
                'nonce' => $this->nonce,
                'url' => $url,
            ];
            if ($useJwk) {
                $protected['jwk'] = $this->jwk();
            } else {
                if ($this->accountUrl === null) {
                    throw new AcmeException('ACME account is not established yet');
                }
                $protected['kid'] = $this->accountUrl;
            }
            $protectedB64 = self::b64u((string) json_encode($protected));
            $payloadB64 = $payload === null
                ? ''
                : self::b64u(is_string($payload) ? $payload : (string) json_encode($payload));
            $signingInput = $protectedB64 . '.' . $payloadB64;
            $der = '';
            if (!openssl_sign($signingInput, $der, $this->accountKey, OPENSSL_ALGO_SHA256)) {
                throw new AcmeException('Failed to sign the ACME request');
            }
            $body = (string) json_encode([
                'protected' => $protectedB64,
                'payload' => $payloadB64,
                'signature' => self::b64u(self::derToRawEcdsa($der, 32)),
            ]);
            $response = Http::withBody($body, 'application/jose+json')->timeout(30)->post($url);
            $nextNonce = $response->header('Replay-Nonce');
            $this->nonce = $nextNonce !== null && $nextNonce !== '' ? $nextNonce : null;

            $type = (string) $response->json('type', '');
            if ($type === 'urn:ietf:params:acme:error:badNonce' && $attempt < 2) {
                $this->nonce = null;
                continue;
            }
            if ($response->status() >= 400 && $type !== '') {
                throw new AcmeException('ACME error from ' . $url . ': ' . $type
                    . ' — ' . (string) $response->json('detail', ''));
            }
            return $response;
        }
    }

    /** @return array{kty: string, crv: string, x: string, y: string} */
    private function jwk(): array
    {
        if ($this->jwk === null) {
            $details = openssl_pkey_get_details($this->accountKey);
            if ($details === false || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC) {
                throw new AcmeException('ACME account key must be an EC key');
            }
            $this->jwk = [
                'kty' => 'EC',
                'crv' => 'P-256',
                'x' => self::b64u(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)),
                'y' => self::b64u(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)),
            ];
        }
        return $this->jwk;
    }

    /** RFC 7638 JWK thumbprint of the account key. */
    private function thumbprint(): string
    {
        $jwk = $this->jwk();
        $canonical = (string) json_encode([
            'crv' => $jwk['crv'],
            'kty' => $jwk['kty'],
            'x' => $jwk['x'],
            'y' => $jwk['y'],
        ]);
        return self::b64u(hash('sha256', $canonical, true));
    }

    private function sleep(): void
    {
        if ($this->pollIntervalSeconds > 0) {
            sleep($this->pollIntervalSeconds);
        }
    }

    private static function b64u(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** Convert an ASN.1 DER ECDSA signature to raw R||S of $size bytes each. */
    private static function derToRawEcdsa(string $der, int $size): string
    {
        $offset = 0;
        $readLength = function () use ($der, &$offset): int {
            $byte = ord($der[$offset++]);
            if ($byte < 0x80) {
                return $byte;
            }
            $count = $byte & 0x7f;
            $length = 0;
            for ($i = 0; $i < $count; $i++) {
                $length = ($length << 8) | ord($der[$offset++]);
            }
            return $length;
        };
        if (ord($der[$offset++]) !== 0x30) {
            throw new AcmeException('Malformed ECDSA signature from openssl_sign');
        }
        $readLength(); // sequence length, value unused
        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            if (ord($der[$offset++]) !== 0x02) {
                throw new AcmeException('Malformed ECDSA signature from openssl_sign');
            }
            $length = $readLength();
            $part = substr($der, $offset, $length);
            $offset += $length;
            $part = ltrim($part, "\0");
            $parts[] = str_pad($part, $size, "\0", STR_PAD_LEFT);
        }
        return $parts[0] . $parts[1];
    }

    /** Best-effort extraction of a challenge error detail from an authz body. */
    private static function challengeErrorDetail(array $authz): string
    {
        foreach ((array) ($authz['challenges'] ?? []) as $challenge) {
            $detail = $challenge['error']['detail'] ?? null;
            if (is_string($detail) && $detail !== '') {
                return $detail;
            }
        }
        return '';
    }
}
