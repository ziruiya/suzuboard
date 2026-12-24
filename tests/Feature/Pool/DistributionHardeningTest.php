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
 * FIX2-D1: hardening gaps G-1/G-2/G-4/G-5/G-6/G-7/G-8.
 * All names fictional. Existing DistributionNativeTest assertions are
 * untouched by this file (except its HRW formula expectation, updated
 * there with the independently recomputed rendezvous formula).
 */
class DistributionHardeningTest extends TestCase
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
        config(['distribution.landing_names' => ['landing-example.com']]);
        // DB-06: pin a literal admin secure_path and re-register routes
        // so adminUrl()/apiUrl() need no production formula replica.
        config(['cache.stores.redis' => ['driver' => 'array']]);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        admin_setting(['secure_path' => 'dist-hard-admin']);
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
        $value = sprintf('hlb%07d', $this->seq);
        return PoolLabel::create(array_merge([
            'label' => $value,
            'parent_domain_id' => $domain->id,
            'fqdn' => $value . '.' . $domain->domain,
            'state' => $state,
            'minted_at' => now(),
        ], $extra));
    }

    private function callApi(?string $vid = null, ?string $host = null, ?string $ip = null)
    {
        $cookies = $vid === null ? [] : ['vid' => $vid];
        // Host is carried by the absolute request URI: Laravel's call()
        // derives HTTP_HOST from the URI, not from a Host header.
        $uri = $host === null ? '/api/current-name' : 'http://' . $host . '/api/current-name';
        $server = $ip === null ? [] : ['REMOTE_ADDR' => $ip];
        return $this->call('GET', $uri, [], $cookies, [], $server);
    }

    private function adminUrl(): string
    {
        return '/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-distribution';
    }

    private function apiUrl(): string
    {
        return '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu/distribution/status';
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'dist-hard-' . uniqid() . '@example.com',
            'password' => password_hash('password123', PASSWORD_DEFAULT),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 1,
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

    // ---- G-8 / G-1: zero labels ----

    public function test_zero_labels_returns_503_without_any_name(): void
    {
        $response = $this->callApi('visitor-zero');
        $response->assertStatus(503);
        $this->assertSame(['error' => 'no_available_name'], $response->json());
    }

    // ---- G-1 fail-closed, three forms ----

    public function test_unconfigured_landing_names_fail_closed_on_both_endpoints(): void
    {
        $label = $this->makeLabel($this->domainA);
        config(['distribution.landing_names' => []]);

        $api = $this->callApi('visitor-g1');
        $api->assertStatus(503);
        $this->assertStringNotContainsString($label->fqdn, (string) $api->getContent());

        $go = $this->get('/go');
        $go->assertStatus(503);
        $this->assertStringNotContainsString($label->fqdn, (string) $go->getContent());
    }

    public function test_all_invalid_landing_entries_fail_closed(): void
    {
        $label = $this->makeLabel($this->domainA);
        config(['distribution.landing_names' => ['https://bad.example/path', 'not a host']]);
        $service = app(DistributionService::class);
        $this->assertFalse($service->landingConfigured());
        $this->assertSame([], $service->landingNames());

        $api = $this->callApi('visitor-g1b');
        $api->assertStatus(503);
        $this->assertStringNotContainsString($label->fqdn, (string) $api->getContent());
        $this->get('/go')->assertStatus(503);
    }

    public function test_all_dead_with_landing_configured_returns_503(): void
    {
        $dead = $this->makeLabel($this->domainA, PoolLabel::STATE_RETIRED);
        $response = $this->callApi('visitor-g1c');
        $response->assertStatus(503);
        $this->assertStringNotContainsString($dead->fqdn, (string) $response->getContent());
    }

    public function test_status_page_flags_landing_not_configured_in_red(): void
    {
        config(['distribution.landing_names' => []]);
        // FIX3 shell: page renders 200 without data and keeps the
        // static allocation wording; the flag itself comes from the API.
        $page = $this->get($this->adminUrl());
        $page->assertOk();
        $page->assertSee('落地名未配置', false);
        $page->assertSee('与发放端点实际发放的集合完全同口径', false);
        // F-TP-15-07: the page side itself must carry the red flag:
        // a hidden banner styled in the red palette (rose 244 63 94)
        // that the page script reveals exactly when the API reports
        // landingConfigured=false.
        $page->assertSee('id="not-configured-banner"', false);
        $page->assertSee('border-color: rgb(244 63 94 / .5); background: rgb(244 63 94 / .08)', false);
        $page->assertSee('if (!data.landingConfigured)', false);
        $page->assertSee("document.getElementById('not-configured-banner').style.display = ''", false);
        $this->actingAsAdmin();
        $response = $this->getJson($this->apiUrl());
        $response->assertOk();
        $this->assertFalse($response->json('landingConfigured'));
        $this->assertSame([], $response->json('landingNames'));
    }

    public function test_host_matching_an_issuance_name_is_refused(): void
    {
        $label = $this->makeLabel($this->domainA);
        $this->makeLabel($this->domainB);

        $api = $this->callApi('visitor-host', $label->fqdn);
        $api->assertStatus(503);
        $this->assertSame(['error' => 'no_available_name'], $api->json());

        $go = $this->call('GET', 'http://' . $label->fqdn . '/go');
        $go->assertStatus(503);
    }

    // ---- G-4 normalization & invalid entries ----

    public function test_landing_match_normalizes_case_trailing_dot_and_whitespace(): void
    {
        $label = $this->makeLabel($this->domainA);
        $other = $this->makeLabel($this->domainB);
        config(['distribution.landing_names' => ['  ' . strtoupper($label->fqdn) . '.  ']]);
        $service = app(DistributionService::class);
        $this->assertSame([$label->fqdn], $service->landingNames());
        $this->assertSame([$label->fqdn], $service->conflicts());
        $this->assertSame([$other->fqdn], $service->issuableNames());
    }

    public function test_invalid_entry_is_flagged_logged_and_does_not_exclude(): void
    {
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = $event;
        });
        $label = $this->makeLabel($this->domainA);
        $bad = 'https://' . $label->fqdn . '/path';
        config(['distribution.landing_names' => ['landing-example.com', $bad]]);
        $service = app(DistributionService::class);

        $this->assertSame([$bad], $service->invalidLandingEntries());
        // The invalid entry must not take part in mutual exclusion:
        // the label it mentions stays issuable.
        $this->assertSame([$label->fqdn], $service->issuableNames());
        $this->assertSame([], $service->conflicts());

        $warnings = array_filter($logged, fn ($e) => $e->level === 'warning'
            && str_contains((string) $e->message, 'invalid landing name'));
        $this->assertNotEmpty($warnings, 'invalid entry must leave a warning log');

        // FIX3: status API lists the invalid entry verbatim; the
        // shell page itself carries no such data.
        $page = $this->get($this->adminUrl());
        $page->assertOk();
        $page->assertDontSee($bad);
        $this->actingAsAdmin();
        $response = $this->getJson($this->apiUrl());
        $response->assertOk();
        $this->assertContains($bad, $response->json('invalidLandingEntries'));
    }

    public function test_env_to_config_parsing_chain(): void
    {
        $raw = ' Landing-Example.COM. , good-example.net , https://bad.example/path ';
        $_SERVER['DIST_LANDING_NAMES'] = $raw;
        $_ENV['DIST_LANDING_NAMES'] = $raw;
        putenv('DIST_LANDING_NAMES=' . $raw);
        try {
            // Real parse through config/distribution.php — no direct
            // config injection of the expected result.
            $parsed = require base_path('config/distribution.php');
            config(['distribution.landing_names' => $parsed['landing_names']]);
            $service = app(DistributionService::class);
            $this->assertSame(['landing-example.com', 'good-example.net'], $service->landingNames());
            $this->assertSame(['https://bad.example/path'], $service->invalidLandingEntries());
            $this->assertTrue($service->landingConfigured());
        } finally {
            unset($_SERVER['DIST_LANDING_NAMES'], $_ENV['DIST_LANDING_NAMES']);
            putenv('DIST_LANDING_NAMES');
        }
    }

    // ---- G-8: landing page carries no identifying feature words ----

    public function test_landing_page_output_has_no_feature_words(): void
    {
        $this->makeLabel($this->domainA);
        $html = strtolower((string) $this->get('/go')->assertOk()->getContent());
        foreach (['xboard', 'v2board', 'suzu', 'vpn'] as $word) {
            $this->assertStringNotContainsString($word, $html, "landing page must not contain '{$word}'");
        }
    }

    // ---- G-2 HRW stability ----

    public function test_hrw_set_changes_only_remap_argmax_visitors(): void
    {
        $service = app(DistributionService::class);
        $names = ['n1.alpha-example.com', 'n2.bravo-example.net', 'n3.alpha-example.com', 'n4.bravo-example.net'];
        for ($i = 0; $i < 60; $i++) {
            $vid = 'hrw-visitor-' . $i;
            $mine = $service->pickName($vid, $names);
            $this->assertNotNull($mine);

            // Removing a name that is NOT mine: assignment unchanged.
            $others = array_values(array_diff($names, [$mine]));
            $victim = $others[0];
            $reduced = array_values(array_diff($names, [$victim]));
            $this->assertSame($mine, $service->pickName($vid, $reduced));

            // Removing MY name: remapped to a surviving name, equal to
            // the HRW pick over the survivors.
            $remapped = $service->pickName($vid, $others);
            $this->assertContains($remapped, $others);
            // F-TP-15-06: for the first visitors the remapped name is
            // pinned to a golden literal computed offline from the
            // rendezvous specification (argmax of sha256(vid|candidate)
            // over the survivor set), so a wrong-but-in-set remap fails.
            $goldenRemap = [
                'hrw-visitor-0' => 'n1.alpha-example.com',
                'hrw-visitor-1' => 'n2.bravo-example.net',
                'hrw-visitor-2' => 'n2.bravo-example.net',
                'hrw-visitor-3' => 'n4.bravo-example.net',
                'hrw-visitor-4' => 'n1.alpha-example.com',
                'hrw-visitor-5' => 'n1.alpha-example.com',
                'hrw-visitor-6' => 'n1.alpha-example.com',
                'hrw-visitor-7' => 'n3.alpha-example.com',
            ];
            if (isset($goldenRemap[$vid])) {
                $this->assertSame($goldenRemap[$vid], $remapped, "HRW remap for {$vid} must land on the survivor-set argmax");
            }

            // Adding a name: either unchanged, or the new name won argmax.
            $extended = array_merge($names, ['n5.alpha-example.com']);
            $afterAdd = $service->pickName($vid, $extended);
            $this->assertTrue($afterAdd === $mine || $afterAdd === 'n5.alpha-example.com',
                'addition may only remap visitors whose argmax is the new name');
        }
    }

    public function test_hrw_api_assignment_survives_unrelated_label_retirement(): void
    {
        $a = $this->makeLabel($this->domainA);
        $b = $this->makeLabel($this->domainB);
        $c = $this->makeLabel($this->domainA);
        $first = $this->callApi('visitor-stable')->assertOk()->json('name');
        $victim = collect([$a, $b, $c])->first(fn ($l) => $l->fqdn !== $first);
        $victim->forceFill(['state' => PoolLabel::STATE_RETIRED])->save();
        $this->assertSame($first, $this->callApi('visitor-stable')->assertOk()->json('name'));

        // Adding a label: assignment is either unchanged or the new label.
        $new = $this->makeLabel($this->domainB);
        $after = $this->callApi('visitor-stable')->assertOk()->json('name');
        $this->assertTrue($after === $first || $after === $new->fqdn);
    }

    // ---- G-5 throttle ----

    public function test_current_name_is_rate_limited_per_ip(): void
    {
        $this->makeLabel($this->domainA);
        // F-TP-15-05: do not hardcode the limiter's numeric threshold
        // (a legitimate retune of the limit must not false-red this
        // test). Drive requests until the limiter answers 429 and pin
        // only the enforcement property: some requests succeed first,
        // and a 429 arrives within a generous bound. The source IP is
        // pinned on every call (F-TP-15-04: the source IP and the vid
        // are varied independently, so a limiter keyed by vid, by
        // cookie or globally cannot pass this test).
        $succeeded = 0;
        $limitedAt = null;
        for ($i = 0; $i < 300; $i++) {
            $status = $this->callApi('visitor-rl', null, '10.10.0.11')->getStatusCode();
            if ($status === 429) {
                $limitedAt = $i;
                break;
            }
            $this->assertSame(200, $status);
            $succeeded++;
        }
        $this->assertNotNull($limitedAt, 'rate limiter never engaged within 300 requests');
        $this->assertGreaterThan(0, $succeeded, 'limiter must let some requests through before engaging');
        // Same IP, different vid: still limited - the key is the IP,
        // not the vid/cookie.
        $this->callApi('visitor-other', null, '10.10.0.11')->assertStatus(429);
        // Different IP, same vid: not affected by the first IP's usage -
        // the limiter is not global either.
        $this->callApi('visitor-rl', null, '10.10.0.12')->assertOk();
    }

    // ---- G-6 cookie flags ----

    public function test_vid_cookie_is_secure_and_httponly(): void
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
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isSecure(), 'vid cookie must be Secure');
        $this->assertTrue($cookie->isHttpOnly(), 'vid cookie must be HttpOnly');
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
        $this->assertSame(2592000, $cookie->getMaxAge());
    }

    // ---- G-7 Vary + conflict log throttling ----

    public function test_current_name_response_varies_on_cookie(): void
    {
        $this->makeLabel($this->domainA);
        $response = $this->callApi('visitor-vary');
        $response->assertOk();
        $this->assertStringContainsString('Cookie', (string) $response->headers->get('Vary'));
    }

    public function test_conflict_warning_log_is_throttled_per_conflict_set(): void
    {
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = $event;
        });
        $conflict = $this->makeLabel($this->domainA);
        $this->makeLabel($this->domainB);
        config(['distribution.landing_names' => [$conflict->fqdn]]);
        $service = app(DistributionService::class);
        $service->issuableNames();
        $service->issuableNames();
        $service->issuableNames();
        $warnings = array_filter($logged, fn ($e) => $e->level === 'warning'
            && str_contains((string) $e->message, 'landing name refused'));
        $this->assertCount(1, $warnings, 'same conflict set must log at most one warning per window');

        // F-TP-15-09: the throttle is a window, not a permanent mute —
        // after the window lapses the same conflict set must warn again.
        $this->travel(6)->minutes();
        $service->issuableNames();
        $warnings = array_filter($logged, fn ($e) => $e->level === 'warning'
            && str_contains((string) $e->message, 'landing name refused'));
        $this->assertCount(2, $warnings, 'conflict warning must re-log after the throttle window expires');
    }
}
