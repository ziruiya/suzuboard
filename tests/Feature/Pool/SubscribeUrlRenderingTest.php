<?php

namespace Tests\Feature\Pool;

use App\Models\PoolLabel;
use App\Models\PoolLabelEvent;
use App\Models\PoolParentDomain;
use App\Models\User;
use App\Services\Pool\CohortAssignmentService;
use App\Services\Pool\LabelStateMachine;
use App\Services\Pool\NullDnsProvisioner;
use App\Services\Pool\LabelGenerator;
use App\Services\Pool\ReplenishmentService;
use App\Models\PoolCohort;
use App\Services\Pool\CircuitBreakerService;
use App\Services\Pool\PoolIssuanceGuard;
use App\Services\Pool\RetirementService;
use App\Services\Pool\SubscribeHostValidator;
use App\Services\Pool\SubscribeUrlRenderer;
use App\Utils\Helper;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * S4 panel wiring tests (council3 verdict 2.2). All data fictional:
 * fictional parent domains, fictional user ids, factory users.
 * Covers the four states the brief requires: cohort assigned /
 * cohort unassigned / registry empty / label retired (QUARANTINED),
 * plus the $subscribe_host dual-condition validator and the nginx
 * map export command.
 */
class SubscribeUrlRenderingTest extends TestCase
{
    use RefreshDatabase;

    private LabelStateMachine $sm;
    private CohortAssignmentService $cohorts;
    private ReplenishmentService $replenish;
    private array $domains = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Environment isolation: Setting::load() caches through the
        // 'redis' cache store (rememberForever), and this machine runs
        // a real Redis, so one test's admin_setting() writes (e.g. the
        // legacy subscribe_url) would bleed into the next test whose
        // database was reset. Point the redis store at the array
        // driver and drop the latched Setting instance.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        $this->app->forgetInstance(\App\Support\Setting::class);
        $this->app->forgetScopedInstances();
        $this->sm = new LabelStateMachine();
        $this->cohorts = new CohortAssignmentService($this->sm);
        $this->replenish = new ReplenishmentService(new LabelGenerator(), new NullDnsProvisioner());
        $specs = [
            ['alpha-example.com', 'com', PoolParentDomain::ROLE_IN_USE],
            ['bravo-example.net', 'net', PoolParentDomain::ROLE_IN_USE],
            ['charlie-example.org', 'org', PoolParentDomain::ROLE_IN_USE],
        ];
        foreach ($specs as [$domain, $tld, $role]) {
            $this->domains[] = PoolParentDomain::create([
                'domain' => $domain,
                'tld' => $tld,
                'registrar' => 'RegistrarFake',
                'dns_provider' => 'DnsFake',
                'role' => $role,
                'enabled' => true,
                'cert_fingerprint' => 'SHA256:fake-' . $domain,
                'key_ref' => 'keystore://' . $domain,
            ]);
        }
    }

    private function mintStock(): void
    {
        foreach ($this->domains as $domain) {
            // F-TP-15-39: a failed mint must fail here, at the fixture,
            // not surface indirectly in later assertions.
            $result = $this->replenish->evaluateDomain($domain, CarbonImmutable::parse('2026-12-19 10:00:00'));
            $this->assertSame(ReplenishmentService::RESULT_MINTED, $result, "mintStock failed for {$domain->domain}");
            $this->assertSame(18, $domain->reserveLabels()->count(), "mintStock must stock 18 reserve labels for {$domain->domain}");
        }
    }

    private function factoryUser(int $id, string $token): User
    {
        return User::forceCreate([
            'id' => $id,
            'email' => 's4-' . $id . '@example.test',
            'password' => bcrypt('password'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => $token,
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    public function test_assigned_cohort_user_gets_cohort_primary_name(): void
    {
        $this->mintStock();
        $cohort = $this->cohorts->createCohort(range(9001, 9013), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $primary = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();
        $this->assertNotNull($primary);

        $token = bin2hex(random_bytes(16));
        $this->factoryUser(9001, $token);

        $url = Helper::getSubscribeUrl($token);
        $this->assertStringStartsWith('https://' . $primary->fqdn . '/', $url);
        $this->assertStringContainsString($token, $url);
    }

    public function test_unassigned_user_falls_back_to_legacy_subscribe_url(): void
    {
        $this->mintStock();
        admin_setting(['subscribe_url' => 'https://legacy-example.test']);
        $token = bin2hex(random_bytes(16));
        $this->factoryUser(9101, $token); // no cohort membership

        $url = Helper::getSubscribeUrl($token);
        $this->assertStringStartsWith('https://legacy-example.test/', $url);
    }

    public function test_empty_registry_falls_back_without_error(): void
    {
        // No domains, no labels at all; legacy list also empty:
        // must return the app's own URL, never throw / blank.
        $token = bin2hex(random_bytes(16));
        $this->factoryUser(9201, $token);

        $url = Helper::getSubscribeUrl($token);
        $this->assertNotEmpty($url);
        $this->assertStringContainsString($token, $url);
        // F-TP-15-36: the fallback target is pinned — the host must be
        // the application's own URL, not just any host carrying the token.
        $this->assertSame(parse_url((string) config('app.url'), PHP_URL_HOST), parse_url($url, PHP_URL_HOST));
        $this->assertStringStartsWith(rtrim((string) config('app.url'), '/') . '/', $url);
    }

    public function test_cohort_with_no_issuable_name_falls_back_to_legacy(): void
    {
        $this->mintStock();
        $cohort = $this->cohorts->createCohort(range(9301, 9313), CarbonImmutable::parse('2026-12-19 11:00:00'));
        foreach ($cohort->activeLabels()->get() as $label) {
            $this->sm->transition($label, PoolLabel::STATE_QUARANTINED, PoolLabelEvent::ACTOR_SYSTEM, null, [], CarbonImmutable::parse('2026-12-19 12:00:00'));
        }
        (new SubscribeUrlRenderer())->forgetCohort($cohort->id);
        admin_setting(['subscribe_url' => 'https://legacy-example.test']);
        $token = bin2hex(random_bytes(16));
        $this->factoryUser(9301, $token);

        $url = Helper::getSubscribeUrl($token);
        $this->assertStringStartsWith('https://legacy-example.test/', $url);
    }

    public function test_quarantined_primary_disappears_within_cache_ttl(): void
    {
        $this->mintStock();
        $cohort = $this->cohorts->createCohort(range(9401, 9413), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $primary = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();
        $token = bin2hex(random_bytes(16));
        $this->factoryUser(9401, $token);

        $before = Helper::getSubscribeUrl($token);
        $this->assertStringContainsString($primary->fqdn, $before);

        // Sentinel flip: PRIMARY -> QUARANTINED.
        $this->sm->transition($primary, PoolLabel::STATE_QUARANTINED, PoolLabelEvent::ACTOR_SYSTEM, null, [], CarbonImmutable::now());

        // F-TP-15-37: the TTL is pinned against the configured value
        // (not merely self-reported as <= 60), and the within-TTL cache
        // behaviour is actually exercised: a re-render before expiry
        // still serves the cached (pre-flip) answer...
        config(['pool.subscribe.cache_ttl_seconds' => 45]);
        $renderer = new SubscribeUrlRenderer();
        $this->assertSame(45, $renderer->cacheTtlSeconds());
        $withinTtl = Helper::getSubscribeUrl($token);
        $this->assertStringContainsString($primary->fqdn, $withinTtl, 'within the TTL the cached answer must still be served');
        // ...but once the cache expires, newly rendered links must no
        // longer contain the quarantined name.
        $this->travel(61)->seconds();
        $after = Helper::getSubscribeUrl($token);
        $this->assertStringNotContainsString($primary->fqdn, $after);
    }

    public function test_quarantine_propagates_in_real_time_within_ttl(): void
    {
        // Real-clock measurement (isolation): with a 2s TTL configured,
        // a quarantined primary must vanish from newly rendered links
        // once the TTL lapses — measured here at ~3s, far inside the
        // verdict's <=60s bound at the production TTL of 60s.
        config(['pool.subscribe.cache_ttl_seconds' => 2]);
        $this->mintStock();
        $cohort = $this->cohorts->createCohort(range(9701, 9713), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $primary = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();
        $token = bin2hex(random_bytes(16));
        $this->factoryUser(9701, $token);

        $this->assertStringContainsString($primary->fqdn, Helper::getSubscribeUrl($token));
        $this->sm->transition($primary, PoolLabel::STATE_QUARANTINED, PoolLabelEvent::ACTOR_SYSTEM, null, [], CarbonImmutable::now());
        // F-TP-15-38: no fixed sleep + loose elapsed bound. Poll with
        // a hard deadline until the quarantined name disappears from
        // newly rendered links; the test passes as soon as propagation
        // happens and fails only if it never does within the deadline.
        $deadline = microtime(true) + 15;
        $after = '';
        do {
            $after = Helper::getSubscribeUrl($token);
            if (!str_contains($after, $primary->fqdn)) {
                break;
            }
            usleep(200000);
        } while (microtime(true) < $deadline);
        $this->assertStringNotContainsString($primary->fqdn, $after, 'quarantined primary must disappear from rendered links within the polling deadline');
    }

    public function test_subscribe_host_dual_condition(): void
    {
        $this->mintStock();
        $cohort = $this->cohorts->createCohort(range(9501, 9513), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $primary = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();
        $validator = new SubscribeHostValidator();

        // ACTIVE label under an in-use parent: both conditions hold.
        $this->assertTrue($validator->isAllowedSubscribeHost($primary->fqdn));
        // Well-formed but unregistered label: suffix ok, registry fails.
        $this->assertFalse($validator->isAllowedSubscribeHost('zzzzzzzzzzzz.' . $this->domains[0]->domain));
        // Malformed label under a real parent: suffix condition fails.
        $this->assertFalse($validator->isAllowedSubscribeHost('not-a-label.' . $this->domains[0]->domain));
        // Unknown parent domain entirely.
        $this->assertFalse($validator->isAllowedSubscribeHost($primary->label . '.unknown-example.com'));
        // After quarantine the exact-match condition must fail closed.
        $this->sm->transition($primary, PoolLabel::STATE_QUARANTINED, PoolLabelEvent::ACTOR_SYSTEM, null, [], CarbonImmutable::now());
        $this->assertFalse($validator->isAllowedSubscribeHost($primary->fqdn));
    }

    private function makeLabel(PoolParentDomain $domain, string $state = PoolLabel::STATE_RESERVE): PoolLabel
    {
        $at = CarbonImmutable::parse('2026-12-19 10:00:00');
        $value = (new LabelGenerator())->generate();
        $label = PoolLabel::create([
            'label' => $value,
            'parent_domain_id' => $domain->id,
            'fqdn' => $value . '.' . $domain->domain,
            'state' => PoolLabel::STATE_RESERVE,
            'minted_at' => $at,
        ]);
        if ($state === PoolLabel::STATE_RETIRED) {
            $this->sm->transition($label, PoolLabel::STATE_QUARANTINED, PoolLabelEvent::ACTOR_SYSTEM, null, [], $at);
            $this->sm->transition($label, PoolLabel::STATE_RETIRED, PoolLabelEvent::ACTOR_SYSTEM, null, [], $at);
        } elseif ($state !== PoolLabel::STATE_RESERVE) {
            $this->sm->transition($label, $state, PoolLabelEvent::ACTOR_SYSTEM, null, [], $at);
        }
        return $label->refresh();
    }

    private function extraDomain(string $domain, string $tld, string $role, bool $enabled = true): PoolParentDomain
    {
        return PoolParentDomain::create([
            'domain' => $domain,
            'tld' => $tld,
            'registrar' => 'RegistrarFake',
            'dns_provider' => 'DnsFake',
            'role' => $role,
            'enabled' => $enabled,
            'cert_fingerprint' => 'SHA256:fake-' . $domain,
            'key_ref' => 'keystore://' . $domain,
        ]);
    }

    public function test_registry_db_exception_falls_back_to_legacy_without_throwing(): void
    {
        // Filing F1: force a genuine DB exception on the registry
        // path (cohort-membership table dropped mid-flight) and prove
        // getSubscribeUrl swallows it and falls back to legacy.
        $this->mintStock();
        $cohort = $this->cohorts->createCohort(range(9801, 9813), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $primary = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();
        admin_setting(['subscribe_url' => 'https://legacy-example.test']);
        $token = bin2hex(random_bytes(16));
        $this->factoryUser(9801, $token);
        $this->assertStringContainsString($primary->fqdn, Helper::getSubscribeUrl($token));

        Schema::drop('pool_cohort_members');

        // Renderer level: null, no exception escapes.
        $this->assertNull((new SubscribeUrlRenderer())->primaryFqdnForUser(9801));
        // Helper level: legacy fallback, no exception escapes.
        $url = Helper::getSubscribeUrl($token);
        $this->assertStringStartsWith('https://legacy-example.test/', $url);
    }

    public function test_hot_spare_parent_labels_are_not_issuable_anywhere(): void
    {
        // Filing F3: guard, validator and map export share one
        // parent-domain condition — enabled AND role=IN_USE. An
        // ACTIVE label on a HOT_SPARE parent must pass nowhere.
        $spare = $this->extraDomain('spare-example.com', 'com', PoolParentDomain::ROLE_HOT_SPARE);
        $label = $this->makeLabel($spare, PoolLabel::STATE_ACTIVE);
        $cohort = PoolCohort::create(['status' => PoolCohort::STATUS_ACTIVE]);
        $label->update(['cohort_id' => $cohort->id, 'slot_role' => PoolLabel::SLOT_PRIMARY]);

        $guard = new PoolIssuanceGuard();
        $this->assertFalse($guard->isIssuable($label->fqdn));
        $this->assertSame([], $guard->issuableNamesForCohort($cohort));
        $this->assertFalse((new SubscribeHostValidator())->isAllowedSubscribeHost($label->fqdn));

        $path = tempnam(sys_get_temp_dir(), 'pool-map-');
        $this->artisan('pool:export-nginx-map', ['path' => $path])->assertExitCode(0);
        $this->assertStringNotContainsString($label->fqdn, file_get_contents($path));
        unlink($path);
    }

    public function test_validator_prefers_longest_nested_parent_domain(): void
    {
        // Filing F4: nested IN_USE parents — the host belongs to the
        // longer (nested) parent; matching the shorter parent first
        // would extract an invalid dotted "label" and wrongly reject.
        $outer = $this->extraDomain('nested-example.com', 'com', PoolParentDomain::ROLE_IN_USE);
        $inner = $this->extraDomain('sub.nested-example.com', 'com', PoolParentDomain::ROLE_IN_USE);
        $label = $this->makeLabel($inner, PoolLabel::STATE_ACTIVE);

        $validator = new SubscribeHostValidator();
        $this->assertTrue($validator->isAllowedSubscribeHost($label->fqdn));
        // A well-formed label directly under the outer parent that is
        // not registered must still fail the registry condition.
        $this->assertFalse($validator->isAllowedSubscribeHost('zzzzzzzzzzzz.' . $outer->domain));
    }

    public function test_retirement_flip_forgets_cached_primary_immediately(): void
    {
        // Filing F2 wiring: RetirementService, when constructed with
        // a SubscribeUrlRenderer, forgets the cohort's cached primary
        // on a confirmed flip — the new link must drop the quarantined
        // name immediately, with no clock travel and no manual forget.
        $this->mintStock();
        $cohort = $this->cohorts->createCohort(range(9901, 9913), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $primary = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();
        $token = bin2hex(random_bytes(16));
        $this->factoryUser(9901, $token);
        $this->assertStringContainsString($primary->fqdn, Helper::getSubscribeUrl($token));

        $retirement = new RetirementService($this->sm, new CircuitBreakerService(), $this->cohorts, new SubscribeUrlRenderer());
        $result = $retirement->confirmRetirement($primary, CarbonImmutable::now());
        $this->assertSame(RetirementService::RESULT_QUARANTINED, $result);

        $after = Helper::getSubscribeUrl($token);
        $this->assertStringNotContainsString($primary->fqdn, $after);
    }

    public function test_nginx_map_export_excludes_quarantined_retired_and_disabled_parent(): void
    {
        // Filing F5: pin the remaining exclusion cells of the export
        // filter (RESERVE is covered by the test below).
        $this->mintStock();
        $quarantined = $this->makeLabel($this->domains[0], PoolLabel::STATE_QUARANTINED);
        $retired = $this->makeLabel($this->domains[1], PoolLabel::STATE_RETIRED);
        $disabledDomain = $this->extraDomain('disabled-example.com', 'com', PoolParentDomain::ROLE_IN_USE, false);
        $onDisabled = $this->makeLabel($disabledDomain, PoolLabel::STATE_ACTIVE);

        $path = tempnam(sys_get_temp_dir(), 'pool-map-');
        $this->artisan('pool:export-nginx-map', ['path' => $path])->assertExitCode(0);
        $content = file_get_contents($path);
        $this->assertStringNotContainsString($quarantined->fqdn, $content);
        $this->assertStringNotContainsString($retired->fqdn, $content);
        $this->assertStringNotContainsString($onDisabled->fqdn, $content);
        unlink($path);
    }

    public function test_nginx_map_export_includes_legacy_companion_names(): void
    {
        // FIX2-F2: legacy names are deployment-injected in production; fixture here.
        config(['pool.subscribe.legacy_names' => ['legacy-a.example.com', 'legacy-b.example.com']]);
        // F7a: the generated include must carry the pre-pool legacy
        // names (config pool.subscribe.legacy_names) under the marked
        // companion section, so replacing the hand-maintained
        // whitelist loses no legacy name's title stamping.
        $this->mintStock();
        $path = tempnam(sys_get_temp_dir(), 'pool-map-');
        $this->artisan('pool:export-nginx-map', ['path' => $path])->assertExitCode(0);
        $content = file_get_contents($path);
        $this->assertStringContainsString('# Legacy companion set (F7a)', $content);
        // DB-06: the companion names and their exact map-line format are
        // pinned literally (the names were set by this test as input;
        // reading them back from config as the expectation was circular).
        foreach (['legacy-a.example.com', 'legacy-b.example.com'] as $name) {
            $this->assertStringContainsString('\\"' . $name . '\\" \\"' . $name . '\\";', $content);
        }
        unlink($path);
    }

    public function test_nginx_map_export_lists_only_active_labels(): void
    {
        $this->mintStock();
        $cohort = $this->cohorts->createCohort(range(9601, 9613), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $primary = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();
        $path = tempnam(sys_get_temp_dir(), 'pool-map-');
        $this->artisan('pool:export-nginx-map', ['path' => $path])->assertExitCode(0);
        $content = file_get_contents($path);
        $this->assertStringContainsString('"' . $primary->fqdn . '"', $content);
        $this->assertStringContainsString('default "";', $content);
        // F-TP-15-41: full-set filter — EVERY active cohort label must
        // be in the map and EVERY reserve label must be absent, not a
        // single-sample spot check.
        foreach ($cohort->activeLabels()->get() as $active) {
            $this->assertStringContainsString('"' . $active->fqdn . '"', $content, "active label {$active->fqdn} missing from nginx map");
        }
        foreach (PoolLabel::where('state', PoolLabel::STATE_RESERVE)->get() as $reserve) {
            $this->assertStringNotContainsString($reserve->fqdn, $content, "reserve label {$reserve->fqdn} leaked into nginx map");
        }
        unlink($path);
    }
}
