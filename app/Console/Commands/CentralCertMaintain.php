<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\Cert\CentralCertIssuer;
use App\Services\CertCredentialReference;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * BF-B: keep panel-central certificates issued and renewed.
 *
 * Scans every node whose cert_config is centrally managed
 * (CertCredentialReference::isCentrallyManaged) and, per node:
 *   - no usable certificate yet  → issue one now;
 *   - certificate expires within the configured renew window
 *     (default 30 days)            → renew;
 *   - certificate does not cover the configured domain → reissue;
 *   - anything else                → leave it alone.
 *
 * The issued cert+key are written back into the node's
 * cert_config; the existing ServerObserver push then delivers
 * them to the agent over the usual node-config channel. A failed
 * issuance NEVER touches the stored cert_config: the node keeps
 * serving its previous certificate (and the agent falls back to
 * its on-disk copy when no fresh content arrives), so a central
 * outage cannot take a node down.
 *
 * Legacy dns/http nodes are not matched by the scan and are
 * never modified — existing machines keep their current flow.
 */
class CentralCertMaintain extends Command
{
    protected $signature = 'certs:central-maintain {--dry-run : Report what would happen, change nothing} {--server= : Only this server id}';

    protected $description = 'Issue/renew panel-central TLS certificates for centrally managed nodes (BF-B)';

    public function handle(): int
    {
        if (!CertCredentialReference::centralIssuanceEnabled()) {
            $this->info('Central certificate issuance is disabled (SUZU_CF_CENTRAL_CERT); nothing to do.');
            return self::SUCCESS;
        }
        // F-P-01-11: hold a whole-run mutex. Without it, two
        // concurrent runs could issue certificates for the same node
        // at the same time and overwrite each other's cert_config
        // (last writer wins, the first issued cert silently lost).
        $lock = Cache::lock('certs:central-maintain', 21600);
        if (!$lock->acquire()) {
            $this->error('another central cert maintenance run is in progress; refusing to start');
            return self::FAILURE;
        }
        try {
            return $this->maintain();
        } finally {
            $lock->release();
        }
    }

    private function maintain(): int
    {
        $issuer = CentralCertIssuer::fromConfig();
        $dryRun = (bool) $this->option('dry-run');
        $onlyId = $this->option('server');
        $renewBeforeDays = (int) config('suzu_endpoint.cloudflare.central_cert.renew_before_days', 30);
        $renewBeforeSeconds = max(0, $renewBeforeDays) * 86400;

        $query = Server::whereNotNull('cert_config');
        if ($onlyId !== null) {
            $query->where('id', (int) $onlyId);
        }
        $issued = $renewed = $skipped = $waiting = $failed = 0;
        foreach ($query->get() as $server) {
            $cert = $server->cert_config;
            if (!CertCredentialReference::isCentrallyManaged($cert)
                || ($cert['cert_mode'] ?? null) !== 'content') {
                // http-mode central nodes are IP-literal nodes whose
                // agent self-issues via HTTP-01; nothing for the
                // centre to do. Legacy nodes are never matched.
                continue;
            }
            $domain = strtolower(trim((string) ($cert['domain'] ?? '')));
            if ($domain === '' || filter_var($domain, FILTER_VALIDATE_IP) !== false) {
                // A content-mode config with no DNS name yet (e.g.
                // hand-edited, name not yet bound): there is nothing
                // to issue against, so park it like the legacy flow
                // parked an unseeded credential set.
                $waiting++;
                $this->line("server {$server->id}: awaiting a DNS name (domain is '{$domain}'), skipped");
                continue;
            }
            $expiry = CertCredentialReference::centralContentExpiry($cert);
            $usable = CertCredentialReference::centralContentUsable($cert);
            $covers = $usable && CertCredentialReference::centralContentCovers($cert, $domain);
            $reason = null;
            if (!$usable) {
                $reason = 'issue (no usable certificate)';
            } elseif (!$covers) {
                $reason = 'reissue (certificate does not cover ' . $domain . ')';
            } elseif ($expiry !== null && $expiry - time() < $renewBeforeSeconds) {
                $reason = 'renew (expires ' . date('Y-m-d', $expiry) . ')';
            }
            if ($reason === null) {
                $skipped++;
                continue;
            }
            if ($dryRun) {
                $this->line("server {$server->id} ({$domain}): would {$reason}");
                if (str_starts_with($reason, 'issue')) {
                    $issued++;
                } else {
                    $renewed++;
                }
                continue;
            }
            try {
                $fresh = $issuer->issue($domain);
            } catch (\Throwable $e) {
                $failed++;
                $this->error("server {$server->id} ({$domain}): {$reason} FAILED — {$e->getMessage()} (stored cert_config left untouched)");
                Log::warning('central cert: maintain failed for server', [
                    'server_id' => $server->id, 'domain' => $domain, 'error' => $e->getMessage(),
                ]);
                continue;
            }
            $cert['cert_content'] = $fresh['cert_content'];
            $cert['key_content'] = $fresh['key_content'];
            $cert['cert_not_after'] = date('Y-m-d H:i:s', $fresh['not_after']);
            $cert['cert_issued_at'] = now()->toDateTimeString();
            $cert['cert_issuer'] = 'panel-central';
            unset($cert['dns_env'], $cert['dns_provider']); // defence in depth: a central config never carries a DNS-01 credential
            $server->cert_config = $cert;
            $server->save();
            if (str_starts_with($reason, 'issue')) {
                $issued++;
            } else {
                $renewed++;
            }
            $this->info("server {$server->id} ({$domain}): {$reason} done, new expiry " . date('Y-m-d', $fresh['not_after']));
        }
        $this->line("central cert maintain: issued={$issued} renewed={$renewed} skipped={$skipped} awaiting-name={$waiting} failed={$failed}" . ($dryRun ? ' (dry-run)' : ''));
        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
