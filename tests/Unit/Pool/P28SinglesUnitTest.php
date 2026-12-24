<?php

namespace Tests\Unit\Pool;

use App\Models\PoolLabel;
use App\Models\PoolParentDomain;
use App\Services\Pool\Dns\CloudflareDnsProvisioner;
use App\Services\Pool\Sentinel\SentinelSignal;
use App\Services\Pool\Sentinel\StateJsonSentinelSource;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * R2-P3-072 (P-28 singles) unit-level fixes: F-P-28-02/03/04
 * (Cloudflare provisioner), F-P-28-20 (signal DTO contract),
 * F-P-28-22 (state source per-name timestamp failures).
 * Fictitious data only.
 */
class P28SinglesUnitTest extends TestCase
{
    /** @var array<int, array{0:string,1:string,2:?array}> */
    private array $calls = [];

    /** @var list<string> */
    private array $tmpFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function domain(): PoolParentDomain
    {
        $m = new PoolParentDomain();
        $m->setRawAttributes(['domain' => 'example-pool.test'], true);
        return $m;
    }

    private function labelWithRef(string $ref): PoolLabel
    {
        $label = new PoolLabel();
        $label->setRawAttributes(['label' => 'abcd2345efgh', 'dns_record_ref' => $ref], true);
        $label->setRelation('parentDomain', $this->domain());
        return $label;
    }

    // ---- F-P-28-04: drifted proxied/ttl must not be silently reused ----

    public function test_existing_record_with_proxied_true_is_not_reused(): void
    {
        $existing = [['id' => 'rec-1', 'type' => 'CNAME', 'name' => 'abcd2345efgh.example-pool.test',
            'content' => 'pool-edge-fictitious.b-cdn.net', 'proxied' => true, 'ttl' => 60]];
        $transport = function (string $method, string $url, ?array $body, string $token) use ($existing): array {
            $this->calls[] = [$method, $url, $body];
            if (str_contains($url, '/zones?')) {
                return [200, ['success' => true, 'result' => [['id' => 'zone-1', 'name' => 'example-pool.test']]]];
            }
            return [200, ['success' => true, 'result' => $existing]];
        };
        $p = new CloudflareDnsProvisioner($transport, 'fictitious-token', 'pool-edge-fictitious.b-cdn.net');
        $this->expectException(RuntimeException::class);
        $p->createRecord($this->domain(), 'abcd2345efgh');
    }

    public function test_existing_record_with_wrong_ttl_is_not_reused(): void
    {
        $existing = [['id' => 'rec-1', 'type' => 'CNAME', 'name' => 'abcd2345efgh.example-pool.test',
            'content' => 'pool-edge-fictitious.b-cdn.net', 'proxied' => false, 'ttl' => 300]];
        $transport = function (string $method, string $url, ?array $body, string $token) use ($existing): array {
            $this->calls[] = [$method, $url, $body];
            if (str_contains($url, '/zones?')) {
                return [200, ['success' => true, 'result' => [['id' => 'zone-1', 'name' => 'example-pool.test']]]];
            }
            return [200, ['success' => true, 'result' => $existing]];
        };
        $p = new CloudflareDnsProvisioner($transport, 'fictitious-token', 'pool-edge-fictitious.b-cdn.net');
        $this->expectException(RuntimeException::class);
        $p->createRecord($this->domain(), 'abcd2345efgh');
    }

    // ---- F-P-28-02: duplicate-record race on POST re-reads and reuses ----

    public function test_create_recovers_from_duplicate_record_race(): void
    {
        $winner = [['id' => 'rec-winner', 'type' => 'CNAME', 'name' => 'abcd2345efgh.example-pool.test',
            'content' => 'pool-edge-fictitious.b-cdn.net', 'proxied' => false, 'ttl' => 60]];
        $gets = 0;
        $transport = function (string $method, string $url, ?array $body, string $token) use (&$gets, $winner): array {
            $this->calls[] = [$method, $url, $body];
            if (str_contains($url, '/zones?')) {
                return [200, ['success' => true, 'result' => [['id' => 'zone-1', 'name' => 'example-pool.test']]]];
            }
            if ($method === 'GET') {
                $gets++;
                // First look-up: nothing there. After the failed POST
                // (the concurrent winner landed), the record exists.
                return [200, ['success' => true, 'result' => $gets === 1 ? [] : $winner]];
            }
            if ($method === 'POST') {
                return [400, ['success' => false, 'errors' => [['code' => 81057, 'message' => 'Record already exists.']]]];
            }
            return [200, ['success' => true, 'result' => []]];
        };
        $p = new CloudflareDnsProvisioner($transport, 'fictitious-token', 'pool-edge-fictitious.b-cdn.net');
        $this->assertSame('rec-winner', $p->createRecord($this->domain(), 'abcd2345efgh'));
        $this->assertSame(2, $gets, 'the recovery path must re-read the record list');
    }

    // ---- F-P-28-03: poisoned dns_record_ref never reaches the URL ----

    public function test_delete_refuses_poisoned_record_ref(): void
    {
        $transport = function (string $method, string $url, ?array $body, string $token): array {
            $this->calls[] = [$method, $url, $body];
            return [200, ['success' => true, 'result' => []]];
        };
        $p = new CloudflareDnsProvisioner($transport, 'fictitious-token', 'pool-edge-fictitious.b-cdn.net');
        try {
            $p->deleteRecord($this->labelWithRef('../../other-record?x=1'));
            $this->fail('a poisoned ref must be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('malformed dns_record_ref', $e->getMessage());
        }
        $this->assertFalse(collect($this->calls)->contains(fn ($c) => $c[0] === 'DELETE'), 'no DELETE may be issued for a poisoned ref');
    }

    // ---- F-P-28-20: SentinelSignal contract enforcement ----

    public function test_signal_rejects_unknown_verdict(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SentinelSignal('a.example.test', 'SOMEWHAT_DEAD', 'r1', CarbonImmutable::now());
    }

    public function test_signal_rejects_empty_fqdn_and_round_key(): void
    {
        try {
            new SentinelSignal('', SentinelSignal::VERDICT_HEALTHY, 'r1', CarbonImmutable::now());
            $this->fail('empty fqdn must be refused');
        } catch (InvalidArgumentException) {
        }
        $this->expectException(InvalidArgumentException::class);
        new SentinelSignal('a.example.test', SentinelSignal::VERDICT_HEALTHY, '  ', CarbonImmutable::now());
    }

    // ---- F-P-28-22: one name's bad timestamp skips only that name ----

    public function test_bad_timestamp_entry_is_skipped_not_fatal(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sentinel-state-') . '.json';
        $this->tmpFiles[] = $path;
        file_put_contents($path, json_encode([
            'version' => 2,
            'updated_at' => '2099-01-01T01:00:00+00:00',
            'domains' => [
                'bad.alpha-example.com' => [
                    'state' => 'HEALTHY', 'evidence_ref' => null,
                    'last_change' => 'not-a-timestamp',
                ],
                'fine.alpha-example.com' => [
                    'state' => 'HEALTHY', 'evidence_ref' => 'evidence-20990101.jsonl#1893456000',
                    'last_change' => '2099-01-01T00:00:00+00:00',
                ],
            ],
        ]));
        $source = new StateJsonSentinelSource($path);
        $signals = iterator_to_array($source->fetchSignals(), false);
        $this->assertCount(1, $signals);
        $this->assertSame('fine.alpha-example.com', $signals[0]->fqdn);
        $this->assertSame(1, $source->skippedCount());
        $this->assertSame(['(bad-timestamp)' => 1], $source->skippedByState());
    }
}
