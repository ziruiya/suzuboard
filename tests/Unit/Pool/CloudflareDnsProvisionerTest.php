<?php

namespace Tests\Unit\Pool;

use App\Models\PoolLabel;
use App\Models\PoolParentDomain;
use App\Services\Pool\Dns\CloudflareDnsProvisioner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * CloudflareDnsProvisioner against a fake transport: fictitious
 * domain, zone and record ids only — no network, no credential.
 */
class CloudflareDnsProvisionerTest extends TestCase
{
    /** @var array<int, array{0:string,1:string,2:?array}> */
    private array $calls = [];

    private function fakeTransport(array $existing = []): callable
    {
        return function (string $method, string $url, ?array $body, string $token) use ($existing): array {
            $this->calls[] = [$method, $url, $body];
            $this->assertSame('fictitious-token', $token);
            if (str_contains($url, '/zones?')) {
                return [200, ['success' => true, 'result' => [['id' => 'zone-fictitious-1', 'name' => 'example-pool.test']]]];
            }
            if ($method === 'GET') {
                return [200, ['success' => true, 'result' => $existing]];
            }
            if ($method === 'POST') {
                return [200, ['success' => true, 'result' => ['id' => 'rec-fictitious-1']]];
            }
            return [200, ['success' => true, 'result' => ['id' => 'rec-fictitious-1']]];
        };
    }

    private function domain(string $name = 'example-pool.test'): PoolParentDomain
    {
        // setRawAttributes: no DB connection exists in unit tests, and
        // mass assignment would consult the schema to check guardability.
        $m = new PoolParentDomain();
        $m->setRawAttributes(['domain' => $name], true);
        return $m;
    }

    public function test_zone_id_is_cached_per_domain_not_globally(): void
    {
        // F-P-28-01 regression: one provisioner instance reused across
        // two parent domains must resolve (and POST into) each
        // domain's OWN zone. The fake zone lookup answers per queried
        // zone name, like the real API.
        $transport = function (string $method, string $url, ?array $body, string $token): array {
            $this->calls[] = [$method, $url, $body];
            if (str_contains($url, '/zones?')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $name = (string) ($q['name'] ?? '');
                return [200, ['success' => true, 'result' => [['id' => 'zone-for-' . $name, 'name' => $name]]]];
            }
            if ($method === 'GET') {
                return [200, ['success' => true, 'result' => []]];
            }
            return [200, ['success' => true, 'result' => ['id' => 'rec-' . ($body['name'] ?? 'x')]]];
        };
        $p = new CloudflareDnsProvisioner($transport, 'fictitious-token', 'pool-edge-fictitious.b-cdn.net');
        $p->createRecord($this->domain('alpha-pool.test'), 'aaaa2345aaaa');
        $p->createRecord($this->domain('beta-pool.test'), 'bbbb2345bbbb');

        $posts = collect($this->calls)->filter(fn ($c) => $c[0] === 'POST')->values();
        $this->assertCount(2, $posts);
        $this->assertStringContainsString('/zones/zone-for-alpha-pool.test/dns_records', $posts[0][1]);
        $this->assertStringContainsString('/zones/zone-for-beta-pool.test/dns_records', $posts[1][1]);
    }

    public function test_create_returns_record_id_and_posts_per_label_cname(): void
    {
        $p = new CloudflareDnsProvisioner($this->fakeTransport(), 'fictitious-token', 'pool-edge-fictitious.b-cdn.net');
        $ref = $p->createRecord($this->domain(), 'abcd2345efgh');
        $this->assertSame('rec-fictitious-1', $ref);
        $post = collect($this->calls)->first(fn ($c) => $c[0] === 'POST');
        $this->assertNotNull($post);
        $this->assertSame('CNAME', $post[2]['type']);
        $this->assertSame('abcd2345efgh.example-pool.test', $post[2]['name']);
        $this->assertSame('pool-edge-fictitious.b-cdn.net', $post[2]['content']);
        $this->assertFalse($post[2]['proxied']);
        $this->assertSame(60, $post[2]['ttl']);
    }

    public function test_create_is_idempotent_for_matching_existing_record(): void
    {
        $existing = [['id' => 'rec-existing-9', 'type' => 'CNAME', 'name' => 'abcd2345efgh.example-pool.test', 'content' => 'pool-edge-fictitious.b-cdn.net']];
        $p = new CloudflareDnsProvisioner($this->fakeTransport($existing), 'fictitious-token', 'pool-edge-fictitious.b-cdn.net');
        $this->assertSame('rec-existing-9', $p->createRecord($this->domain(), 'abcd2345efgh'));
        $this->assertFalse(collect($this->calls)->contains(fn ($c) => $c[0] === 'POST'));
    }

    public function test_delete_uses_stored_record_ref(): void
    {
        $p = new CloudflareDnsProvisioner($this->fakeTransport(), 'fictitious-token', 'pool-edge-fictitious.b-cdn.net');
        $label = new PoolLabel();
        $label->setRawAttributes(['label' => 'abcd2345efgh', 'dns_record_ref' => 'rec-fictitious-1'], true);
        $label->setRelation('parentDomain', $this->domain());
        $p->deleteRecord($label);
        $delete = collect($this->calls)->first(fn ($c) => $c[0] === 'DELETE');
        $this->assertNotNull($delete);
        $this->assertStringEndsWith('/zones/zone-fictitious-1/dns_records/rec-fictitious-1', $delete[1]);
    }

    public function test_missing_token_is_refused(): void
    {
        putenv('POOL_CF_API_TOKEN');
        $p = new CloudflareDnsProvisioner($this->fakeTransport(), '', 'pool-edge-fictitious.b-cdn.net');
        $this->expectException(RuntimeException::class);
        $p->createRecord($this->domain(), 'abcd2345efgh');
    }
}
