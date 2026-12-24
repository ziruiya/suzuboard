<?php

namespace Tests\Feature\Pool;

use App\Models\PoolLabel;
use App\Models\PoolParentDomain;
use App\Models\User;
use App\Services\Pool\DistributionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * FIX-D1: native distribution page — behaviour equivalence with the
 * isolated candidate (dist-page-20261219, self-test 14/14) plus the
 * two-layer separation ruling (2026-12-20 17:09). All names fictional.
 */
class DistributionNativeTest extends TestCase
{
    use RefreshDatabase;

    private PoolParentDomain $domainA;
    private PoolParentDomain $domainB;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->domainA = $this->makeDomain('alpha-example.com');
        $this->domainB = $this->makeDomain('bravo-example.net');
        // FIX2-D1 G-1: the public surface is fail-closed without a
        // configured landing name, so the suite configures a fictional
        // non-conflicting one by default; G-1 tests override it.
        config(['distribution.landing_names' => ['landing-example.com']]);
        // DB-06: pin a literal admin secure_path and re-register routes
        // so adminUrl()/apiUrl() need no production formula replica.
        config(['cache.stores.redis' => ['driver' => 'array']]);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        admin_setting(['secure_path' => 'dist-native-admin']);
        \Illuminate\Support\Facades\Route::setRoutes(new \Illuminate\Routing\RouteCollection());
        (new \App\Providers\RouteServiceProvider($this->app))->map();
        \Illuminate\Support\Facades\Route::getRoutes()->refreshNameLookups();
    }

    private function makeDomain(string $domain, bool $enabled = true): PoolParentDomain
    {
        return PoolParentDomain::create([
            'domain' => $domain,
            'tld' => str_contains($domain, '.net') ? 'net' : 'com',
            'registrar' => 'RegistrarA',
            'dns_provider' => 'DnsHostA',
            'role' => PoolParentDomain::ROLE_IN_USE,
            'enabled' => $enabled,
        ]);
    }

    private function makeLabel(PoolParentDomain $domain, string $state = PoolLabel::STATE_ACTIVE, array $extra = []): PoolLabel
    {
        $this->seq++;
        $value = sprintf('lbl%07d', $this->seq);
        return PoolLabel::create(array_merge([
            'label' => $value,
            'parent_domain_id' => $domain->id,
            'fqdn' => $value . '.' . $domain->domain,
            'state' => $state,
            'minted_at' => now(),
        ], $extra));
    }

    private function callApi(?string $vid = null)
    {
        $cookies = $vid === null ? [] : ['vid' => $vid];
        return $this->call('GET', '/api/current-name', [], $cookies);
    }

    private function adminUrl(): string
    {
        // DB-06: literal secure path set by this suite in setUp (routes
        // re-registered there); the production fallback derivation
        // (crc32b of app.key) is no longer replicated in the test.
        return '/dist-native-admin/suzu-distribution';
    }

    private function apiUrl(): string
    {
        return '/api/v2/dist-native-admin/suzu/distribution/status';
    }

    private function makeUser(array $overrides = []): User
    {
        // Same forceCreate shape as Tests\TotpTestCase::makeUser.
        return User::forceCreate(array_merge([
            'email' => 'dist-test-' . uniqid() . '@example.com',
            'password' => password_hash('password123', PASSWORD_DEFAULT),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            // F-TP-15-15: safe default — non-admin; tests that need an
            // administrator opt in explicitly via overrides.
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function actingAsAdmin(): void
    {
        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
    }

    // ---- candidate equivalence ----

    public function test_same_visitor_always_gets_same_name(): void
    {
        $this->makeLabel($this->domainA);
        $this->makeLabel($this->domainB);
        $this->makeLabel($this->domainA);
        $first = $this->callApi('visitor-fixed-1')->assertOk()->json('name');
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame($first, $this->callApi('visitor-fixed-1')->assertOk()->json('name'));
        }
    }

    public function test_different_visitors_land_within_issuable_set(): void
    {
        $a = $this->makeLabel($this->domainA);
        $b = $this->makeLabel($this->domainB);
        $c = $this->makeLabel($this->domainA);
        $set = [$a->fqdn, $b->fqdn, $c->fqdn];
        $hits = array_fill_keys($set, 0);
        for ($i = 0; $i < 40; $i++) {
            $name = $this->callApi('visitor-' . $i)->assertOk()->json('name');
            $this->assertContains($name, $set);
            $hits[$name]++;
        }
        // F-TP-15-14: a merely non-degenerate split is not enough —
        // every name must carry a real share and no name may absorb
        // nearly all visitors (bounds are loose vs. the deterministic
        // HRW outcome, but a collapsed distribution fails).
        foreach ($hits as $fqdn => $count) {
            $this->assertGreaterThanOrEqual(4, $count, "{$fqdn} received a degenerate share of visitors");
            $this->assertLessThanOrEqual(26, $count, "{$fqdn} absorbed a degenerate share of visitors");
        }
    }

    public function test_issuable_set_only_active_with_enabled_parent(): void
    {
        $active = $this->makeLabel($this->domainA, PoolLabel::STATE_ACTIVE);
        $this->makeLabel($this->domainA, PoolLabel::STATE_RESERVE);
        $disabledDomain = $this->makeDomain('off-example.com', false);
        $this->makeLabel($disabledDomain, PoolLabel::STATE_ACTIVE);
        $service = app(DistributionService::class);
        $this->assertSame([$active->fqdn], $service->issuableNames());
    }

    public function test_quarantined_name_is_never_issued(): void
    {
        $good = $this->makeLabel($this->domainA);
        $this->makeLabel($this->domainB, PoolLabel::STATE_QUARANTINED);
        $this->assertSame([$good->fqdn], app(DistributionService::class)->issuableNames());
    }

    public function test_retired_name_is_never_issued(): void
    {
        $good = $this->makeLabel($this->domainA);
        $this->makeLabel($this->domainB, PoolLabel::STATE_RETIRED);
        $this->assertSame([$good->fqdn], app(DistributionService::class)->issuableNames());
    }

    public function test_sentinel_confirmed_polluted_name_is_never_issued(): void
    {
        // Registry equivalent of candidate DNS_INJECTION_CONFIRMED: the
        // label has been flipped to QUARANTINED with reason
        // SENTINEL_CONFIRMED by the retirement chain.
        $good = $this->makeLabel($this->domainA);
        $this->makeLabel($this->domainB, PoolLabel::STATE_QUARANTINED, [
            'quarantine_reason' => PoolLabel::REASON_SENTINEL_CONFIRMED,
            'quarantined_at' => now(),
        ]);
        $this->assertSame([$good->fqdn], app(DistributionService::class)->issuableNames());
    }

    public function test_dead_state_map_covers_all_candidate_dead_states(): void
    {
        $this->assertSame(
            ['DNS_INJECTION_CONFIRMED', 'QUARANTINED', 'DEAD', 'RETIRED'],
            array_keys(DistributionService::DEAD_STATE_MAP)
        );
        foreach (DistributionService::DEAD_STATE_MAP as $registryState) {
            $this->assertNotSame(PoolLabel::STATE_ACTIVE, $registryState);
            $this->assertContains($registryState, [PoolLabel::STATE_QUARANTINED, PoolLabel::STATE_RETIRED]);
        }
    }

    public function test_all_dead_returns_503_without_any_name(): void
    {
        $dead1 = $this->makeLabel($this->domainA, PoolLabel::STATE_QUARANTINED);
        $dead2 = $this->makeLabel($this->domainB, PoolLabel::STATE_RETIRED);
        $response = $this->callApi('visitor-x');
        $response->assertStatus(503);
        $this->assertSame(['error' => 'no_available_name'], $response->json());
        $this->assertStringNotContainsString($dead1->fqdn, $response->getContent());
        $this->assertStringNotContainsString($dead2->fqdn, $response->getContent());
    }

    public function test_landing_page_source_has_no_names_and_only_one_button(): void
    {
        $label = $this->makeLabel($this->domainA);
        $response = $this->get('/go');
        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringNotContainsString($label->fqdn, $html);
        $this->assertStringNotContainsString($this->domainA->domain, $html);
        $this->assertSame(1, substr_count($html, '<button'));
        $this->assertStringContainsString('点击跳转到主页', $html);
    }

    public function test_first_visit_sets_vid_cookie_with_candidate_attributes(): void
    {
        $this->makeLabel($this->domainA);
        $response = $this->callApi(null);
        $response->assertOk();
        $cookie = null;
        foreach ($response->headers->getCookies() as $c) {
            if ($c->getName() === 'vid') {
                $cookie = $c;
            }
        }
        $this->assertNotNull($cookie, 'first visit must set the vid cookie');
        $this->assertSame(2592000, $cookie->getMaxAge());
        $this->assertSame('/', $cookie->getPath());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $cookie->getValue());
    }

    public function test_existing_vid_cookie_is_reused_and_not_reset(): void
    {
        $only = $this->makeLabel($this->domainA);
        $response = $this->callApi('0123456789abcdef');
        $response->assertOk();
        foreach ($response->headers->getCookies() as $c) {
            $this->assertNotSame('vid', $c->getName(), 'existing vid must not be re-set');
        }
        // F-TP-15-13: with a single issuable name the expected answer
        // is pinned to the fixture's literal fqdn, not recomputed
        // through the service under test at assertion time.
        $this->assertSame($only->fqdn, $response->json('name'));
    }

    public function test_issued_url_is_https_url_of_assigned_name(): void
    {
        $label = $this->makeLabel($this->domainA);
        $response = $this->callApi('visitor-url');
        $response->assertOk();
        $this->assertSame($label->fqdn, $response->json('name'));
        $this->assertSame('https://' . $label->fqdn . '/', $response->json('url'));
    }

    public function test_pick_is_deterministic_and_matches_hrw_formula(): void
    {
        // Created out of fqdn order: the set must be ordered by label id.
        $first = $this->makeLabel($this->domainB);
        $second = $this->makeLabel($this->domainA);
        $service = app(DistributionService::class);
        $names = $service->issuableNames();
        $this->assertSame([$first->fqdn, $second->fqdn], $names);
        // DB-06 golden HRW picks, computed once with an independent
        // implementation of the rendezvous spec (argmax of
        // sha256(vid . '|' . name)) and frozen as literals — the test no
        // longer re-derives the formula in-test. Candidates in id order:
        // lbl0000001.bravo-example.net, lbl0000002.alpha-example.com.
        $goldenPicks = [
            'alpha' => 'lbl0000001.bravo-example.net',
            'beta' => 'lbl0000001.bravo-example.net',
            'gamma' => 'lbl0000001.bravo-example.net',
            'delta' => 'lbl0000002.alpha-example.com',
        ];
        foreach ($goldenPicks as $vid => $expected) {
            $this->assertSame($expected, $service->pickName($vid, $names), "vid {$vid}");
        }
    }

    public function test_admin_status_page_matches_database(): void
    {
        $good = $this->makeLabel($this->domainA);
        $dead = $this->makeLabel($this->domainB, PoolLabel::STATE_QUARANTINED);

        // FIX3 shell page: no token needed, renders 200, and the shell
        // HTML must not leak any pool name; it only carries the fetch
        // marker for the data endpoint.
        $page = $this->get($this->adminUrl());
        $page->assertOk();
        $page->assertDontSee($good->fqdn);
        $page->assertDontSee($dead->fqdn);
        $page->assertSee('ACTIVE 总数');
        $page->assertSee('sha256(vid)', false);
        $page->assertSee('/suzu/distribution', false);

        // Data now comes from the JSON endpoint (admin token).
        $this->actingAsAdmin();
        $response = $this->getJson($this->apiUrl());
        $response->assertOk();
        $response->assertJsonStructure([
            'landingNames', 'issuableNames', 'conflicts', 'excluded',
            'activeTotal', 'landingConfigured', 'invalidLandingEntries',
        ]);
        $this->assertContains($good->fqdn, $response->json('issuableNames'));
        $excludedFqdns = array_column($response->json('excluded'), 'fqdn');
        $this->assertContains($dead->fqdn, $excludedFqdns);
        // DB-06: status values pinned against the fixture's known state
        // (one ACTIVE label, one QUARANTINED, landing configured in
        // setUp), not read back from the same DistributionService the
        // endpoint proxies.
        $this->assertSame(1, $response->json('activeTotal'));
        $this->assertSame([$good->fqdn], $response->json('issuableNames'));
        $this->assertSame(['landing-example.com'], $response->json('landingNames'));
    }

    public function test_admin_status_page_blocks_unauthenticated_and_non_admin(): void
    {
        $good = $this->makeLabel($this->domainA);
        $dead = $this->makeLabel($this->domainB, PoolLabel::STATE_QUARANTINED);

        // FIX3: the shell page itself is public (200, no names), the
        // data endpoint is what the 'admin' middleware guards.
        $page = $this->get($this->adminUrl());
        $page->assertOk();
        $page->assertDontSee($good->fqdn);
        $page->assertDontSee($dead->fqdn);

        // Unauthenticated API: 403 and no pool name in the response.
        $response = $this->getJson($this->apiUrl());
        $response->assertForbidden();
        $response->assertDontSee($good->fqdn);
        $response->assertDontSee($dead->fqdn);

        // Authenticated but not an administrator: still blocked.
        Sanctum::actingAs($this->makeUser(['is_admin' => 0]));
        $response = $this->getJson($this->apiUrl());
        $response->assertForbidden();
        $response->assertDontSee($good->fqdn);
        $response->assertDontSee($dead->fqdn);

        // Banned administrator: the middleware rejects banned users too.
        Sanctum::actingAs($this->makeUser(['is_admin' => 1, 'banned' => 1]));
        $this->getJson($this->apiUrl())->assertForbidden();
    }

    // ---- two-layer separation (2026-12-20 17:09) ----

    public function test_landing_name_active_is_not_issued(): void
    {
        $landing = $this->makeLabel($this->domainA);
        $normal = $this->makeLabel($this->domainB);
        config(['distribution.landing_names' => [$landing->fqdn]]);
        $service = app(DistributionService::class);
        $this->assertSame([$normal->fqdn], $service->issuableNames());
        // F-TP-15-16: on a single-element issuable set the HRW result
        // is constant by construction; a handful of distinct visitors
        // pins the exclusion, a 20x loop adds no coverage.
        $seen = [];
        for ($i = 0; $i < 3; $i++) {
            $seen[] = $this->callApi('visitor-l' . $i)->assertOk()->json('name');
        }
        $this->assertSame([$normal->fqdn], array_values(array_unique($seen)));
    }

    public function test_conflict_name_refused_with_warning_and_flagged_on_status_page(): void
    {
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = $event;
        });
        $conflict = $this->makeLabel($this->domainA);
        $normal = $this->makeLabel($this->domainB);
        config(['distribution.landing_names' => [$conflict->fqdn]]);
        $service = app(DistributionService::class);
        $this->assertSame([$conflict->fqdn], $service->conflicts());
        $this->assertSame([$normal->fqdn], $service->issuableNames());
        $warnings = array_filter($logged, fn ($e) => $e->level === 'warning'
            && str_contains((string) $e->message, 'landing name refused'));
        $this->assertNotEmpty($warnings, 'conflict refusal must leave a warning log');
        $this->actingAsAdmin();
        $response = $this->getJson($this->apiUrl());
        $response->assertOk();
        $this->assertContains($conflict->fqdn, $response->json('conflicts'));
    }

    public function test_other_visitors_still_served_when_conflict_exists(): void
    {
        $conflict = $this->makeLabel($this->domainA);
        $a = $this->makeLabel($this->domainB);
        $b = $this->makeLabel($this->domainA);
        config(['distribution.landing_names' => [$conflict->fqdn]]);
        for ($i = 0; $i < 20; $i++) {
            $name = $this->callApi('visitor-c' . $i)->assertOk()->json('name');
            $this->assertContains($name, [$a->fqdn, $b->fqdn]);
        }
    }

    public function test_all_remaining_names_landing_only_returns_503(): void
    {
        // All-dead judgement happens AFTER landing names are removed:
        // the only ACTIVE name is a landing name, so nothing is issuable.
        $landing = $this->makeLabel($this->domainA);
        $this->makeLabel($this->domainB, PoolLabel::STATE_RETIRED);
        config(['distribution.landing_names' => [$landing->fqdn]]);
        $response = $this->callApi('visitor-only-landing');
        $response->assertStatus(503);
        $this->assertStringNotContainsString($landing->fqdn, $response->getContent());
    }
}
