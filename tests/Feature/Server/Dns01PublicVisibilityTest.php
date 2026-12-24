<?php

namespace Tests\Feature\Server;

use App\Services\Cert\AcmeException;
use App\Services\Cert\CloudflareDns01Challenge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * F-BFB-3 phase B: CloudflareDns01Challenge::waitVisible() must
 * not release the DNS-01 challenge on the Cloudflare API view
 * alone. After the API readback (phase A), every configured
 * public DoH source must serve the exact TXT digest (phase B) —
 * the gate is ALL sources (2-of-2 with the defaults), because
 * LE validates from multiple vantage points and the 2026-12-13
 * staging failure was precisely a half-converged anycast state
 * where one view already served the record and LE's did not.
 *
 * All HTTP is faked; the challenge is constructed with zero
 * poll intervals and a 1s public budget so the timeout cases
 * stay fast.
 */
class Dns01PublicVisibilityTest extends TestCase
{
    // Same app/DB lifecycle as the sibling cert suites: this
    // worktree's sqlite test DB is a real file (phpunit.xml's
    // :memory: resolves to disk), and a class that boots the app
    // without RefreshDatabase leaves the file in a state the
    // next class's migrate:fresh can trip over (intermittent
    // "database is locked" in the following class's setUp).
    use RefreshDatabase;

    private const DIGEST = 'dGVzdC1kaWdlc3QtMDEyMzQ1Njc4OTA';

    private \stdClass $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fake = new \stdClass();
        $this->fake->cfTxt = null;
        $this->fake->seen = ['cloudflare' => false, 'google' => false];
        $this->fake->dataOverride = ['cloudflare' => null, 'google' => null];
        $this->fake->queries = ['cloudflare' => 0, 'google' => 0];

        Http::fake([
            'api.cloudflare.com/*' => fn (Request $request) => $this->fakeCloudflare($request),
            'cloudflare-dns.com/*' => fn (Request $request) => $this->fakeDoh($request, 'cloudflare'),
            'dns.google/*' => fn (Request $request) => $this->fakeDoh($request, 'google'),
            '*' => Http::response(['error' => 'unexpected url'], 404),
        ]);
    }

    private function fakeCloudflare(Request $request): mixed
    {
        $url = $request->url();
        if (str_contains($url, '/dns_records')) {
            $records = $this->fake->cfTxt === null ? [] : [[
                'id' => 'rec-1', 'type' => 'TXT',
                'name' => '_acme-challenge.node1.example.test',
                'content' => $this->fake->cfTxt,
            ]];
            return Http::response(['success' => true, 'result' => $records]);
        }
        return Http::response([
            'success' => true,
            'result' => [['id' => 'zone-1', 'name' => 'example.test']],
            'result_info' => ['total_pages' => 1],
        ]);
    }

    private function fakeDoh(Request $request, string $source): mixed
    {
        $this->fake->queries[$source]++;
        if (!$this->fake->seen[$source] || $this->fake->cfTxt === null) {
            return Http::response(['Status' => 3, 'Answer' => []], 200);
        }
        $data = $this->fake->dataOverride[$source] ?? '"' . $this->fake->cfTxt . '"';
        return Http::response([
            'Status' => 0,
            'Answer' => [[
                'name' => '_acme-challenge.node1.example.test.',
                'type' => 16,
                'TTL' => 60,
                'data' => $data,
            ]],
        ], 200);
    }

    private function challenge(int $publicTimeoutSeconds = 1): CloudflareDns01Challenge
    {
        return new CloudflareDns01Challenge(
            token: 'panel-cf-token-not-a-secret',
            baseUrl: 'https://api.cloudflare.com/client/v4',
            pollIntervalSeconds: 0,
            propagationTimeoutSeconds: 5,
            publicPollInitialSeconds: 0,
            publicPollMaxSeconds: 0,
            publicTimeoutSeconds: $publicTimeoutSeconds,
            publicRequestTimeoutSeconds: 5,
        );
    }

    /** Case 1: API-visible but publicly invisible -> no release. */
    public function test_api_visible_but_publicly_invisible_does_not_release(): void
    {
        $this->fake->cfTxt = self::DIGEST;
        // Both public sources keep answering NXDOMAIN.
        try {
            $this->challenge()->waitVisible('node1.example.test', self::DIGEST);
            $this->fail('waitVisible released the challenge on the API view alone');
        } catch (AcmeException $e) {
            $this->assertStringContainsString('public resolvers', $e->getMessage());
        }
        // Both public sources really were consulted.
        $this->assertGreaterThan(0, $this->fake->queries['cloudflare']);
        $this->assertGreaterThan(0, $this->fake->queries['google']);
    }

    /** Case 2: both public sources serve the exact digest -> release. */
    public function test_both_public_sources_seeing_the_digest_releases(): void
    {
        $this->fake->cfTxt = self::DIGEST;
        $this->fake->seen = ['cloudflare' => true, 'google' => true];

        $this->challenge()->waitVisible('node1.example.test', self::DIGEST);

        $this->assertGreaterThan(0, $this->fake->queries['cloudflare']);
        $this->assertGreaterThan(0, $this->fake->queries['google']);
    }

    /** Case 3: only one of two sources sees it -> still no release (ALL-sources gate). */
    public function test_a_single_public_source_is_not_enough(): void
    {
        $this->fake->cfTxt = self::DIGEST;

        $this->fake->seen = ['cloudflare' => true, 'google' => false];
        // DB-06: pin the rejection REASON (all-sources gate unmet) and
        // that both public sources were actually consulted — a bare
        // expectException passed on any AcmeException from any stage.
        try {
            $this->challenge()->waitVisible('node1.example.test', self::DIGEST);
            $this->fail('waitVisible released although google did not see the digest');
        } catch (AcmeException $e) {
            $this->assertStringContainsString('public resolvers', $e->getMessage());
        }
        $this->assertGreaterThan(0, $this->fake->queries['cloudflare']);
        $this->assertGreaterThan(0, $this->fake->queries['google']);
    }

    public function test_a_single_public_source_is_not_enough_mirrored(): void
    {
        $this->fake->cfTxt = self::DIGEST;

        $this->fake->seen = ['cloudflare' => false, 'google' => true];
        try {
            $this->challenge()->waitVisible('node1.example.test', self::DIGEST);
            $this->fail('waitVisible released although cloudflare did not see the digest');
        } catch (AcmeException $e) {
            $this->assertStringContainsString('public resolvers', $e->getMessage());
        }
        $this->assertGreaterThan(0, $this->fake->queries['cloudflare']);
        $this->assertGreaterThan(0, $this->fake->queries['google']);
    }

    /** TXT data habits differ per provider; quoted and multi-string forms must compare equal. */
    public function test_public_txt_data_is_normalized_before_comparison(): void
    {
        $this->fake->cfTxt = self::DIGEST;
        $this->fake->seen = ['cloudflare' => true, 'google' => true];
        // Cloudflare-style: whole value in one quoted string.
        $this->fake->dataOverride['cloudflare'] = '"' . self::DIGEST . '"';
        // Multi-string form: the digest split across two quoted chunks.
        $half = intdiv(strlen(self::DIGEST), 2);
        $this->fake->dataOverride['google'] = '"' . substr(self::DIGEST, 0, $half) . '" "' . substr(self::DIGEST, $half) . '"';

        $this->challenge()->waitVisible('node1.example.test', self::DIGEST);

        $this->assertGreaterThan(0, $this->fake->queries['google']);
    }

    /** A different digest in the public view (stale record) must not release either. */
    public function test_a_stale_public_digest_does_not_release(): void
    {
        $this->fake->cfTxt = self::DIGEST;
        $this->fake->seen = ['cloudflare' => true, 'google' => true];
        $this->fake->dataOverride['google'] = '"b2xkLXN0YWxlLWRpZ2VzdA"';

        try {
            $this->challenge()->waitVisible('node1.example.test', self::DIGEST);
            $this->fail('waitVisible released on a stale public digest');
        } catch (AcmeException $e) {
            $this->assertStringContainsString('public resolvers', $e->getMessage());
        }
        $this->assertGreaterThan(0, $this->fake->queries['cloudflare']);
        $this->assertGreaterThan(0, $this->fake->queries['google']);
    }
}
