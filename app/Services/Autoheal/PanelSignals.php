<?php

namespace App\Services\Autoheal;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Panel-computed signals (design 1.3 / M-03), reworked per GPT review
 * M-06: every signal here is a REAL measurement taken by this code -
 * subscription domains are actually requested, DNS is actually resolved,
 * and the values the judgement engine consumes come from this collection
 * chain, not from pre-seeded metadata.
 */
class PanelSignals
{
    public function __construct(private JudgementEngine $engine)
    {
    }

    public function collect(CarbonImmutable $now): array
    {
        $out = ['machine_seen_age' => 0, 'config_drift' => 0, 'relay_state' => 0, 'dns_events' => 0, 'subscription_reach' => 0];
        $machines = AutohealDb::table('autoheal_objects')->where('object_type', 'machine')->whereNotNull('machine_id')->get();
        foreach ($machines as $obj) {
            $m = DB::table('v2_server_machine')->find($obj->machine_id);
            if (!$m) {
                continue;
            }
            $age = $m->last_seen_at ? max(0, $now->timestamp - (int) $m->last_seen_at) : 999999;
            $this->engine->recordObservation((int) $obj->id, 'panel', 'panel.machine_seen_age', ['seconds' => $age], $now);
            $out['machine_seen_age']++;

            if (isset($m->relay_config_version, $m->relay_applied_version)) {
                $expected = (int) $m->relay_config_version;
                $applied = (int) $m->relay_applied_version;
                $drift = $expected !== $applied;
                $reason = !$drift ? null : (($m->relay_last_error ?? null) ? 'apply_error' : 'version_behind');
                $this->engine->recordObservation((int) $obj->id, 'panel', 'panel.config_drift', [
                    'drift' => $drift, 'reason' => $reason, 'expected' => $expected, 'applied' => $applied,
                ], $now);
                $out['config_drift']++;
                $relayState = !$drift ? 'APPLIED' : (($m->relay_last_error ?? null) ? 'BROKEN' : 'CONFLICT');
                $this->engine->recordObservation((int) $obj->id, 'panel', 'panel.relay_applied_state', ['state' => $relayState], $now);
                $out['relay_state']++;
            }
        }

        // dns_expected: REAL recursive resolution performed here; the
        // result is persisted back into the object's metadata by this
        // chain (last_recursive + last_dns_check_at). Authoritative
        // expectation comes from the registry entry; a confirmed
        // authoritative-vs-recursive divergence is an EVENT (V09), and
        // plain TTL cache lag (authoritative not yet confirmed) is not.
        foreach (AutohealDb::table('autoheal_objects')->where('object_type', 'dns_alias')->get() as $obj) {
            $domain = $obj->display_name;
            if (!$domain) {
                continue;
            }
            // F-P-16-09: AAAA answers count too - a domain that only
            // publishes AAAA records is resolvable, and judging it
            // "no recursive answer" made IPv6-only resolution
            // invisible to this chain.
            $records = @dns_get_record($domain, DNS_A + DNS_AAAA);
            $ips = self::extractIps($records);
            sort($ips);
            $meta = json_decode($obj->metadata ?? 'null', true) ?: [];
            $meta['last_recursive'] = $ips;
            $meta['last_dns_check_at'] = $now->toDateTimeString();
            // Authoritative side (M-06-R1): a REAL direct query to the
            // domain's authoritative nameserver, performed by this chain
            // on every collect. Only a successful authoritative answer
            // confirms the expectation; failure leaves it unconfirmed
            // and no divergence event may fire on stale data.
            $auth = DnsAuthoritative::lookupA($domain);
            if ($auth !== null && $auth['ips'] !== []) {
                $meta['authoritative_measured'] = $auth['ips'];
                $meta['authoritative_ns'] = $auth['ns'];
                $meta['authoritative_confirmed'] = true;
                $meta['authoritative_checked_at'] = $now->toDateTimeString();
            } else {
                // No valid authoritative answer this round: the previous
                // measurement is STALE and must not confirm anything
                // (M-06-R2). Expectation registration is untouched - it
                // is configuration, not measurement.
                $meta['authoritative_confirmed'] = false;
                $meta['authoritative_checked_at'] = $now->toDateTimeString();
            }
            ShadowAudit::update('autoheal_objects', (int) $obj->id, [
                'metadata' => json_encode($meta), 'updated_at' => $now->toDateTimeString(),
            ], 'signals');
            $this->engine->recordObservation((int) $obj->id, 'panel', 'panel.dns_recursive', ['ips' => $ips], $now, null, $domain);
            // Judge divergence on the FRESHLY WRITTEN metadata (M-06-R2:
            // the pre-update object carried last round's measurement).
            $fresh = AutohealDb::table('autoheal_objects')->find($obj->id);
            if ($this->dnsDivergence($fresh, $ips, $now)) {
                $out['dns_events']++;
            }
        }

        // subscription_reach: REAL HTTPS requests to the five subscription
        // domains, with status / latency / error class recorded.
        $panelObj = AutohealDb::table('autoheal_objects')->where('object_key', 'panel:self')->first();
        if (!$panelObj) {
            $panelObj = AutohealDb::table('autoheal_objects')->find(
                (new ObjectRegistry())->upsertObject('external_resource', 'panel:self', ['display_name' => 'panel self'])
            );
        }
        foreach ((array) config('autoheal.subscription_domains') as $domain) {
            $started = microtime(true);
            $ok = false;
            $status = null;
            $errorClass = null;
            try {
                // F-P-16-07: the probe User-Agent is deployment
                // configuration (autoheal.probe_user_agent), not a
                // hard-coded product string stamped into every target
                // domain's server/CDN logs.
                $resp = Http::timeout(5)->withHeaders(['User-Agent' => (string) config('autoheal.probe_user_agent')])
                    ->get('https://' . $domain . '/');
                $status = $resp->status();
                // F-P-16-08: only a success/redirect status proves the
                // subscription endpoint is actually being served. A
                // 401/403/404 (parked domain, removed path, blocked
                // client) is NOT reachability - the previous status<500
                // rule fed exactly those to the engine as ok.
                $ok = $status >= 200 && $status < 400;
            } catch (\Throwable $e) {
                $errorClass = self::classifyReachError($e);
            }
            $this->engine->recordObservation((int) $panelObj->id, 'panel', 'panel.subscription_reach', [
                'domain' => $domain, 'ok' => $ok, 'status' => $status,
                'rtt_ms' => (int) round((microtime(true) - $started) * 1000),
                'error_class' => $errorClass,
            ], $now, null, $domain);
            $out['subscription_reach']++;
        }
        return $out;
    }

    /**
     * Confirmed authoritative-vs-recursive divergence -> external
     * dependency change EVENT only, never a death verdict (V09).
     * Returns true when an event row was recorded.
     */
    public function dnsDivergence(object $obj, array $recursiveIps, CarbonImmutable $now): bool
    {
        $meta = json_decode($obj->metadata ?? 'null', true) ?: [];
        // Three separated values (M-06-R2): the REGISTERED expectation
        // (configuration: what the panel assigned), the AUTHORITATIVE
        // MEASUREMENT (only when fresh - checked within 20 minutes and
        // confirmed this round), and the RECURSIVE measurement (passed
        // in). Stale authoritative data never fires an event.
        $measured = $meta['authoritative_measured'] ?? $meta['authoritative_all'] ?? [];
        $checkedAt = isset($meta['authoritative_checked_at'])
            ? CarbonImmutable::parse($meta['authoritative_checked_at'], 'UTC') : null;
        $freshAuth = ($meta['authoritative_confirmed'] ?? false) && $measured !== []
            && $checkedAt !== null && $checkedAt->diffInSeconds($now) <= 1200;
        if (!$freshAuth) {
            return false;
        }
        $expectation = $meta['registered_expectation'] ?? $meta['expected_authoritative'] ?? null;
        $expectationViolated = $expectation !== null && !in_array($expectation, $measured, true);
        $recursiveDiverged = $recursiveIps !== [] && array_intersect($measured, $recursiveIps) === [];
        if (!$expectationViolated && !$recursiveDiverged) {
            return false;
        }
        $auth = $measured[0];
        $already = AutohealDb::table('autoheal_external_events')->where('object_id', $obj->id)
            ->where('detected_at', '>', $now->subHour()->toDateTimeString())->exists();
        if ($already) {
            return false;
        }
        ShadowAudit::insert('autoheal_external_events', [
            'object_id' => $obj->id, 'event_type' => 'external_dependency_change',
            'detail' => json_encode(['authoritative' => $auth, 'recursive' => $recursiveIps]),
            'detected_at' => $now->toDateTimeString(),
        ], 'signals');
        return true;
    }

    /**
     * IP addresses from a dns_get_record() result set: A answers carry
     * 'ip', AAAA answers carry 'ipv6' (F-P-16-09).
     *
     * @param array|false $records
     * @return string[]
     */
    public static function extractIps($records): array
    {
        $ips = [];
        if (is_array($records)) {
            foreach ($records as $r) {
                if (!empty($r['ip'])) {
                    $ips[] = (string) $r['ip'];
                }
                if (!empty($r['ipv6'])) {
                    $ips[] = (string) $r['ipv6'];
                }
            }
        }
        return $ips;
    }

    /**
     * F-P-16-11: timeout classification must not hinge on one English
     * substring of one HTTP client version. cURL reports timeouts as
     * error 28 with several wordings ("timed out", "Timeout was
     * reached", "connection timeout"); all of them are timeouts, and
     * only genuinely other failures are connect_error.
     */
    public static function classifyReachError(\Throwable $e): string
    {
        $msg = strtolower($e->getMessage());
        if (str_contains($msg, 'timed out') || str_contains($msg, 'timeout')
            || str_contains($msg, 'curl error 28')) {
            return 'timeout';
        }
        return 'connect_error';
    }

    /** Cert registry scan: graded alerts at the TIGHTEST matching tier. */
    public function certScan(CarbonImmutable $now): int
    {
        $alerts = 0;
        foreach (AutohealDb::table('autoheal_cert_registry')->get() as $row) {
            if (!$row->expires_at) {
                continue;
            }
            $days = (int) floor($now->diffInSeconds(CarbonImmutable::parse($row->expires_at, 'UTC'), false) / 86400);
            $tier = null;
            foreach ([7, 14, 30] as $threshold) { // tightest first (M-06)
                if ($days <= $threshold) {
                    $tier = $threshold;
                    break;
                }
            }
            if ($tier === null) {
                continue;
            }
            $obj = AutohealDb::table('autoheal_objects')->where('object_type', 'dns_alias')
                ->where('object_key', 'dns_alias:' . $row->domain)->first();
            // F-P-16-10: use the constructor-injected engine, like
            // collect() does - a second, config-built engine made cert
            // alerts ignore the injected configuration/test double.
            $this->engine->alert(
                $obj?->id, 'cert_expiry_' . $tier . 'd',
                "certificate for {$row->domain} expires in {$days} days (manual renewal path)",
                $tier <= 7 ? 'critical' : 'warning'
            );
            $alerts++;
        }
        return $alerts;
    }
}
