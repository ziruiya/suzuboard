<?php

namespace Tests\Feature\Pool;

use App\Console\Commands\PoolCohortsBootstrap;
use App\Models\PoolCohort;
use App\Models\PoolCohortMember;
use App\Models\PoolLabel;
use App\Models\PoolLabelEvent;
use App\Models\PoolParentDomain;
use App\Models\User;
use App\Services\Pool\CohortAssignmentService;
use App\Services\Pool\LabelGenerator;
use App\Services\Pool\LabelStateMachine;
use App\Services\Pool\NullDnsProvisioner;
use App\Services\Pool\ReplenishmentService;
use App\Services\Pool\SubscribeUrlRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Batch-2 tools: pool:cohorts-bootstrap (predicate, bin packing,
 * existence validation, cap/spread, dry-run fidelity) and
 * pool:cohorts-dissolve (full rollback cycle + re-bootstrap).
 */
class CohortBootstrapDissolveTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<PoolParentDomain> */
    private array $domains = [];

    protected function setUp(): void
    {
        parent::setUp();
        $mint = new ReplenishmentService(new LabelGenerator(), new NullDnsProvisioner());
        foreach (['boot-a.example', 'boot-b.example', 'boot-c.example', 'boot-d.example'] as $name) {
            $domain = PoolParentDomain::create([
                'domain' => $name, 'tld' => 'example',
                'registrar' => 'batch2-test', 'dns_provider' => 'cloudflare',
                'role' => PoolParentDomain::ROLE_IN_USE, 'enabled' => true,
            ]);
            $mint->forceMint($domain, 40);
            $this->domains[] = $domain;
        }
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'boot-test-' . uniqid() . '@example.com',
            'password' => password_hash('password123', PASSWORD_DEFAULT),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'plan_id' => 5,
            'expired_at' => time() + 86400 * 30,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    /** @return list<int> */
    private function makeEligibleUsers(int $count): array
    {
        // The very first user created in a fresh DB takes id=1, which
        // the predicate excludes; keep creating until $count truly
        // eligible (non-excluded) users exist.
        $ids = [];
        while (count($ids) < $count) {
            $id = (int) $this->makeUser()->id;
            if (!in_array($id, PoolCohortsBootstrap::EXCLUDED_IDS, true)) {
                $ids[] = $id;
            }
        }
        sort($ids);
        return $ids;
    }

    public function test_bin_packing_balanced_13_14_and_group_count(): void
    {
        $ids = range(1, 136);
        $groups = PoolCohortsBootstrap::planGroups($ids);
        $this->assertCount(10, $groups);
        $this->assertSame([14, 14, 14, 14, 14, 14, 13, 13, 13, 13], array_map('count', $groups));
        $this->assertSame($ids, array_merge(...$groups));
        $this->assertSame([], PoolCohortsBootstrap::leftoverIds($ids));

        $this->assertSame([range(1, 12)], PoolCohortsBootstrap::planGroups(range(1, 12)));
        $this->assertSame([range(1, 15)], PoolCohortsBootstrap::planGroups(range(1, 15)));
        $this->assertSame([[1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15], [16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30]],
            PoolCohortsBootstrap::planGroups(range(1, 30)));
        $sizes28 = array_map('count', PoolCohortsBootstrap::planGroups(range(1, 28)));
        $this->assertSame([14, 14], $sizes28);

        // 16..23 cannot be partitioned into legal [12,15] groups:
        // one group of 15, the rest is leftover.
        $this->assertSame([range(1, 15)], PoolCohortsBootstrap::planGroups(range(1, 16)));
        $this->assertSame([16], PoolCohortsBootstrap::leftoverIds(range(1, 16)));

        $this->assertSame([], PoolCohortsBootstrap::planGroups(range(1, 11)));
        $this->assertSame(range(1, 11), PoolCohortsBootstrap::leftoverIds(range(1, 11)));
        $this->assertSame([], PoolCohortsBootstrap::planGroups([]));
    }

    public function test_predicate_exclusions(): void
    {
        $eligible = $this->makeEligibleUsers(12);

        // Excluded ids, each with otherwise-eligible attributes.
        // (id=1 already exists: it was the first user the helper made,
        // with eligible attributes, and is excluded by id alone.)
        $this->assertNotNull(User::find(1));
        foreach ([429, 451, 488] as $excludedId) {
            $this->makeUser(['id' => $excludedId]);
        }
        // One violation each.
        $this->makeUser(['banned' => 1]);
        $this->makeUser(['plan_id' => null]);
        $this->makeUser(['expired_at' => time() - 100]);
        $this->makeUser(['expired_at' => 0]);

        $exit = Artisan::call('pool:cohorts-bootstrap');
        $this->assertSame(0, $exit, Artisan::output());

        $this->assertSame(1, PoolCohort::count());
        $memberIds = PoolCohortMember::query()->whereNull('left_at')->pluck('user_id')
            ->map(fn ($i) => (int) $i)->sort()->values()->all();
        $this->assertSame($eligible, $memberIds);
        foreach ([1, 429, 451, 488] as $excludedId) {
            $this->assertNotContains($excludedId, $memberIds);
        }
    }

    public function test_predicate_null_expiry_is_not_eligible_but_future_expiry_is(): void
    {
        // Batch-3-pre ruling: a NULL expired_at marks a lifetime /
        // never-expiring account and is NOT eligible, whatever the
        // plan (production user 351 is plan 1 with NULL expiry and
        // must not be grouped; the audited production count is 134).
        $nullPlan1 = $this->makeUser(['plan_id' => 1, 'expired_at' => null]);
        $nullPlan3 = $this->makeUser(['plan_id' => 3, 'expired_at' => null]);
        // A plan-1 account whose expired_at lies in the future IS
        // eligible (production id 2 shape).
        $futurePlan1 = $this->makeUser(['plan_id' => 1, 'expired_at' => time() + 86400]);

        $eligible = PoolCohortsBootstrap::eligibleUserIds();
        $this->assertNotContains((int) $nullPlan1->id, $eligible, 'NULL-expiry plan 1 must not be eligible');
        $this->assertNotContains((int) $nullPlan3->id, $eligible, 'NULL-expiry plan 3 must not be eligible');
        $this->assertContains((int) $futurePlan1->id, $eligible, 'future-expiry plan 1 must be eligible');
    }

    public function test_existence_validation_aborts_with_zero_writes(): void
    {
        $ids = $this->makeEligibleUsers(12);
        $ids[] = 999999;
        try {
            PoolCohortsBootstrap::assertUsersExist($ids);
            $this->fail('assertUsersExist must throw for a missing user id');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('999999', $e->getMessage());
        }
        $this->assertSame(0, PoolCohort::count());
        $this->assertSame(0, PoolCohortMember::count());
    }

    public function test_bootstrap_cap_spread_and_dry_run_fidelity(): void
    {
        $this->makeEligibleUsers(30);
        $reserveBefore = PoolLabel::where('state', PoolLabel::STATE_RESERVE)->count();

        // Dry-run first: zero writes, parseable predictions.
        $exit = Artisan::call('pool:cohorts-bootstrap', ['--dry-run' => true]);
        $dryOutput = Artisan::output();
        $this->assertSame(0, $exit, $dryOutput);
        $this->assertSame(0, PoolCohort::count());
        $this->assertSame(0, PoolCohortMember::count());
        $this->assertSame($reserveBefore, PoolLabel::where('state', PoolLabel::STATE_RESERVE)->count());
        $this->assertStringContainsString('summary eligible=30 groups=2 users_grouped=30 labels_to_activate=6 leftover=0', $dryOutput);

        $predicted = [];
        foreach (explode("\n", $dryOutput) as $line) {
            if (preg_match('/^group (\d+) primary (\S+) backup1 (\S+) backup2 (\S+)$/', trim($line), $m)) {
                $predicted[(int) $m[1]] = [$m[2], $m[3], $m[4]];
            }
        }
        $this->assertCount(2, $predicted);

        // Domain counts: PRIMARY sums to groups, BACKUP to 2*groups.
        $primarySum = 0;
        $backupSum = 0;
        foreach (explode("\n", $dryOutput) as $line) {
            if (preg_match('/^domain_count PRIMARY \S+ (\d+)$/', trim($line), $m)) {
                $primarySum += (int) $m[1];
            }
            if (preg_match('/^domain_count BACKUP \S+ (\d+)$/', trim($line), $m)) {
                $backupSum += (int) $m[1];
            }
        }
        $this->assertSame(2, $primarySum);
        $this->assertSame(4, $backupSum);

        // Real run: predictions must match what createCohort activated.
        $exit = Artisan::call('pool:cohorts-bootstrap');
        $this->assertSame(0, $exit, Artisan::output());
        $cohorts = PoolCohort::query()->orderBy('id')->get();
        $this->assertCount(2, $cohorts);

        $service = new CohortAssignmentService(new LabelStateMachine());
        $primaryDomains = [];
        foreach ($cohorts as $idx => $cohort) {
            $labels = $cohort->activeLabels()->get();
            $this->assertCount(3, $labels);
            $this->assertSame(3, $labels->pluck('parent_domain_id')->unique()->count(), 'labels must sit on 3 distinct domains');
            $actual = [
                $labels->firstWhere('slot_role', PoolLabel::SLOT_PRIMARY)->fqdn,
                $labels->firstWhere('slot_role', PoolLabel::SLOT_BACKUP1)->fqdn,
                $labels->firstWhere('slot_role', PoolLabel::SLOT_BACKUP2)->fqdn,
            ];
            $this->assertSame($predicted[$idx + 1], $actual, 'dry-run prediction must equal the real activation');
            $primaryDomains[] = $labels->firstWhere('slot_role', PoolLabel::SLOT_PRIMARY)->parent_domain_id;
            foreach ($this->domains as $domain) {
                $share = $service->domainUserShare((int) $domain->id);
                $this->assertLessThanOrEqual(0.51, $share, "domain {$domain->domain} share {$share} exceeds cold-start-tolerant bound");
            }
        }
        $this->assertSame(2, count(array_unique($primaryDomains)), 'two cohorts must not share one PRIMARY domain here');
    }

    public function test_dissolve_full_cycle_and_rebootstrap(): void
    {
        $ids = $this->makeEligibleUsers(12);
        $this->assertSame(0, Artisan::call('pool:cohorts-bootstrap'));
        $cohort = PoolCohort::query()->firstOrFail();

        $renderer = app(SubscribeUrlRenderer::class);
        $this->assertNotNull($renderer->primaryFqdnForUser($ids[0]), 'cache primed with the cohort primary');

        // Dry-run dissolve: planned actions only, DB untouched.
        $exit = Artisan::call('pool:cohorts-dissolve', ['cohort_id' => $cohort->id, '--dry-run' => true]);
        $dryOutput = Artisan::output();
        $this->assertSame(0, $exit, $dryOutput);
        $this->assertSame(3, substr_count($dryOutput, 'demote '));
        $this->assertSame(PoolCohort::STATUS_ACTIVE, $cohort->fresh()->status);
        $this->assertSame(12, PoolCohortMember::whereNull('left_at')->count());
        $this->assertSame(3, PoolLabel::where('state', PoolLabel::STATE_ACTIVE)->count());

        // Real dissolve.
        $exit = Artisan::call('pool:cohorts-dissolve', ['cohort_id' => $cohort->id]);
        $this->assertSame(0, $exit, Artisan::output());
        $this->assertSame(PoolCohort::STATUS_DISSOLVED, $cohort->fresh()->status);
        $this->assertSame(0, PoolCohortMember::whereNull('left_at')->count());
        $this->assertSame(12, PoolCohortMember::whereNotNull('left_at')->count());
        $labels = PoolLabel::query()->whereIn('id', $cohort->labels()->pluck('id'))->get();
        foreach ($labels as $label) {
            $this->assertSame(PoolLabel::STATE_RESERVE, $label->state);
            $this->assertNull($label->cohort_id);
            $this->assertNull($label->slot_role);
        }
        $this->assertSame(3, PoolLabelEvent::where('event', PoolLabelEvent::EVENT_DEMOTED_TO_RESERVE)->count());
        $this->assertNull($renderer->primaryFqdnForUser($ids[0]), 'dissolved cohort must no longer render a primary');

        // The same users can be re-grouped by a fresh bootstrap run.
        $this->assertSame(0, Artisan::call('pool:cohorts-bootstrap'));
        $newCohort = PoolCohort::query()->where('status', PoolCohort::STATUS_ACTIVE)->firstOrFail();
        $this->assertNotSame($cohort->id, $newCohort->id);
        $memberIds = $newCohort->currentMembers()->pluck('user_id')->map(fn ($i) => (int) $i)->sort()->values()->all();
        $this->assertSame($ids, $memberIds);
    }

    public function test_dissolve_unknown_and_already_dissolved_fail(): void
    {
        $this->assertSame(1, Artisan::call('pool:cohorts-dissolve', ['cohort_id' => 999999]));

        $this->makeEligibleUsers(12);
        $this->assertSame(0, Artisan::call('pool:cohorts-bootstrap'));
        $cohort = PoolCohort::query()->firstOrFail();
        $this->assertSame(0, Artisan::call('pool:cohorts-dissolve', ['cohort_id' => $cohort->id]));
        $this->assertSame(1, Artisan::call('pool:cohorts-dissolve', ['cohort_id' => $cohort->id]));
    }

    public function test_plan_groups_max_cohorts_cap_is_a_prefix_of_the_full_packing(): void
    {
        $ids = range(1, 136);
        $full = PoolCohortsBootstrap::planGroups($ids);
        $capped = PoolCohortsBootstrap::planGroups($ids, 1);
        $this->assertCount(1, $capped);
        $this->assertSame($full[0], $capped[0], 'capped plan must reuse the full-packing first group verbatim');
        $this->assertSame(array_slice($ids, count($full[0])), PoolCohortsBootstrap::leftoverIds($ids, 1));
        $this->assertSame($full, PoolCohortsBootstrap::planGroups($ids, 99), 'a cap above the group count changes nothing');
        $this->assertSame($full, PoolCohortsBootstrap::planGroups($ids, null), 'no cap keeps the legacy packing');
        $this->assertSame([], PoolCohortsBootstrap::planGroups(range(1, 11), 1));
    }

    public function test_max_cohorts_one_creates_exactly_one_group_and_dry_run_matches(): void
    {
        $ids = $this->makeEligibleUsers(30);

        $exit = Artisan::call('pool:cohorts-bootstrap', ['--dry-run' => true, '--max-cohorts' => 1]);
        $dryOutput = Artisan::output();
        $this->assertSame(0, $exit, $dryOutput);
        $this->assertSame(0, PoolCohort::count(), 'dry-run must not write');
        $this->assertStringContainsString('summary eligible=30 groups=1 users_grouped=15 labels_to_activate=3 leftover=15', $dryOutput);
        $predicted = null;
        foreach (explode("\n", $dryOutput) as $line) {
            if (preg_match('/^group 1 primary (\S+) backup1 (\S+) backup2 (\S+)$/', trim($line), $m)) {
                $predicted = [$m[1], $m[2], $m[3]];
            }
        }
        $this->assertNotNull($predicted, 'dry-run must predict the single group names');
        $this->assertStringContainsString('leftover members ' . implode(',', array_slice($ids, 15)), $dryOutput);

        $exit = Artisan::call('pool:cohorts-bootstrap', ['--max-cohorts' => 1]);
        $this->assertSame(0, $exit, Artisan::output());
        $this->assertSame(1, PoolCohort::count(), 'capped run must create exactly one cohort');
        $cohort = PoolCohort::query()->firstOrFail();
        $memberIds = $cohort->currentMembers()->pluck('user_id')->map(fn ($i) => (int) $i)->sort()->values()->all();
        $this->assertSame(array_slice($ids, 0, 15), $memberIds);
        $labels = $cohort->activeLabels()->get();
        $actual = [
            $labels->firstWhere('slot_role', PoolLabel::SLOT_PRIMARY)->fqdn,
            $labels->firstWhere('slot_role', PoolLabel::SLOT_BACKUP1)->fqdn,
            $labels->firstWhere('slot_role', PoolLabel::SLOT_BACKUP2)->fqdn,
        ];
        $this->assertSame($predicted, $actual, 'capped dry-run prediction must equal the capped real run');

        // The remaining users stay eligible and are grouped by the next run.
        $exit = Artisan::call('pool:cohorts-bootstrap');
        $this->assertSame(0, $exit, Artisan::output());
        $this->assertSame(2, PoolCohort::count());
        $second = PoolCohort::query()->where('id', '!=', $cohort->id)->firstOrFail();
        $secondIds = $second->currentMembers()->pluck('user_id')->map(fn ($i) => (int) $i)->sort()->values()->all();
        $this->assertSame(array_slice($ids, 15), $secondIds);
    }

    public function test_parse_primary_exclude_domains_normalises(): void
    {
        $this->assertSame(
            ['suzu.club', 'example.com'],
            PoolCohortsBootstrap::parsePrimaryExcludeDomains([' Suzu.CLUB, example.com ', 'suzu.club', ''])
        );
        $this->assertSame([], PoolCohortsBootstrap::parsePrimaryExcludeDomains([]));
    }

    public function test_primary_exclude_domains_never_primary_and_dry_run_matches(): void
    {
        $this->makeEligibleUsers(30);
        $excluded = $this->domains[0]->domain;

        $exit = Artisan::call('pool:cohorts-bootstrap', ['--dry-run' => true, '--primary-exclude-domains' => [$excluded]]);
        $dryOutput = Artisan::output();
        $this->assertSame(0, $exit, $dryOutput);
        $this->assertSame(0, PoolCohort::count(), 'dry-run must not write');
        $predicted = [];
        foreach (explode("\n", $dryOutput) as $line) {
            if (preg_match('/^group (\d+) primary (\S+) backup1 (\S+) backup2 (\S+)$/', trim($line), $m)) {
                $predicted[(int) $m[1]] = [$m[2], $m[3], $m[4]];
                $this->assertStringNotContainsString('.' . $excluded, $m[2], 'dry-run PRIMARY must never sit on the excluded domain');
            }
        }
        $this->assertCount(2, $predicted);
        // The dry-run domain tally must show zero PRIMARY on the excluded domain.
        $this->assertStringNotContainsString("domain_count PRIMARY {$excluded} ", $dryOutput);

        $exit = Artisan::call('pool:cohorts-bootstrap', ['--primary-exclude-domains' => [$excluded]]);
        $this->assertSame(0, $exit, Artisan::output());
        $cohorts = PoolCohort::query()->orderBy('id')->get();
        $this->assertCount(2, $cohorts);
        foreach ($cohorts as $idx => $cohort) {
            $labels = $cohort->activeLabels()->with('parentDomain')->get();
            $primary = $labels->firstWhere('slot_role', PoolLabel::SLOT_PRIMARY);
            $this->assertNotSame($excluded, $primary->parentDomain->domain, 'real-run PRIMARY must never sit on the excluded domain');
            $this->assertSame(3, $labels->pluck('parent_domain_id')->unique()->count(), '3-domain spread invariant must hold');
            $actual = [
                $primary->fqdn,
                $labels->firstWhere('slot_role', PoolLabel::SLOT_BACKUP1)->fqdn,
                $labels->firstWhere('slot_role', PoolLabel::SLOT_BACKUP2)->fqdn,
            ];
            $this->assertSame($predicted[$idx + 1], $actual, 'constrained dry-run prediction must equal the real activation');
        }
    }

    public function test_primary_exclude_all_domains_skips_every_group_safely(): void
    {
        $this->makeEligibleUsers(30);
        $all = array_map(fn ($d) => $d->domain, $this->domains);

        $exit = Artisan::call('pool:cohorts-bootstrap', ['--dry-run' => true, '--primary-exclude-domains' => $all]);
        $dryOutput = Artisan::output();
        $this->assertSame(0, $exit, $dryOutput);
        $this->assertStringContainsString('group 1 skipped: no PRIMARY-eligible parent domain', $dryOutput);
        $this->assertStringContainsString('group 2 skipped: no PRIMARY-eligible parent domain', $dryOutput);
        $this->assertStringContainsString('summary eligible=30 groups=0 users_grouped=0 labels_to_activate=0 leftover=30 skipped_groups=2', $dryOutput);
        $this->assertSame(0, PoolCohort::count());

        $exit = Artisan::call('pool:cohorts-bootstrap', ['--primary-exclude-domains' => $all]);
        $realOutput = Artisan::output();
        $this->assertSame(0, $exit, $realOutput);
        $this->assertStringContainsString('group 1 skipped:', $realOutput);
        $this->assertStringContainsString('skipped_groups=2', $realOutput);
        $this->assertSame(0, PoolCohort::count(), 'a fully constrained run must create nothing, not violate the constraint');
        $this->assertSame(0, PoolCohortMember::count());
        $this->assertSame(0, PoolLabel::where('state', PoolLabel::STATE_ACTIVE)->count());
    }

    public function test_service_create_cohort_with_all_domains_excluded_throws_and_rolls_back(): void
    {
        $service = new CohortAssignmentService(new LabelStateMachine());
        $all = array_map(fn ($d) => $d->domain, $this->domains);
        try {
            $service->createCohort(range(900001, 900012), null, $all);
            $this->fail('createCohort must refuse when every domain is PRIMARY-excluded');
        } catch (\App\Services\Pool\PrimaryDomainUnavailableException $e) {
            $this->assertStringContainsString('PRIMARY-eligible', $e->getMessage());
        }
        $this->assertSame(0, PoolCohort::count());
        $this->assertSame(0, PoolCohortMember::count());
    }

    public function test_max_cohorts_rejects_non_positive_values(): void
    {
        $this->makeEligibleUsers(12);
        $this->assertSame(1, Artisan::call('pool:cohorts-bootstrap', ['--max-cohorts' => 0]));
        $this->assertSame(0, PoolCohort::count());
    }

    public function test_bootstrap_rerun_only_groups_new_users(): void
    {
        $first = $this->makeEligibleUsers(12);
        $this->assertSame(0, Artisan::call('pool:cohorts-bootstrap'));
        $firstCohort = PoolCohort::query()->firstOrFail();

        $second = $this->makeEligibleUsers(12);
        $this->assertSame(0, Artisan::call('pool:cohorts-bootstrap'));

        $this->assertSame(2, PoolCohort::count());
        $firstMembers = $firstCohort->currentMembers()->pluck('user_id')->map(fn ($i) => (int) $i)->sort()->values()->all();
        $this->assertSame($first, $firstMembers);
        $secondCohort = PoolCohort::query()->where('id', '!=', $firstCohort->id)->firstOrFail();
        $secondMembers = $secondCohort->currentMembers()->pluck('user_id')->map(fn ($i) => (int) $i)->sort()->values()->all();
        $this->assertSame($second, $secondMembers);
    }

    public function test_landing_names_are_never_picked_for_any_slot(): void
    {
        $this->makeEligibleUsers(12);

        // The earliest-minted reserve label of every domain is what
        // FIFO selection reaches first (PRIMARY, BACKUP1, BACKUP2 -
        // and the fourth domain's earliest is the first backfill
        // candidate). Declare all four landing names via the real
        // config path (DIST_LANDING_NAMES -> distribution.landing_names
        // -> DistributionService::landingNames()).
        $landingFqdns = [];
        foreach ($this->domains as $domain) {
            $earliest = PoolLabel::query()
                ->where('parent_domain_id', $domain->id)
                ->where('state', PoolLabel::STATE_RESERVE)
                ->orderBy('minted_at')->orderBy('id')
                ->firstOrFail();
            $landingFqdns[] = $earliest->fqdn;
        }
        config(['distribution.landing_names' => $landingFqdns]);

        // Dry-run must plan exactly what the real run activates, and
        // neither may touch a landing name.
        $exit = Artisan::call('pool:cohorts-bootstrap', ['--dry-run' => true]);
        $dryOutput = Artisan::output();
        $this->assertSame(0, $exit, $dryOutput);
        $predicted = null;
        foreach (explode("\n", $dryOutput) as $line) {
            if (preg_match('/^group 1 primary (\S+) backup1 (\S+) backup2 (\S+)$/', trim($line), $m)) {
                $predicted = [$m[1], $m[2], $m[3]];
            }
        }
        $this->assertNotNull($predicted, 'dry-run must predict the group names');
        foreach ($predicted as $fqdn) {
            $this->assertNotContains($fqdn, $landingFqdns, 'dry-run must never plan a landing name');
        }

        $exit = Artisan::call('pool:cohorts-bootstrap');
        $this->assertSame(0, $exit, Artisan::output());
        $cohort = PoolCohort::query()->firstOrFail();
        $labels = $cohort->activeLabels()->get();
        $this->assertCount(3, $labels);
        $actual = [
            $labels->firstWhere('slot_role', PoolLabel::SLOT_PRIMARY)->fqdn,
            $labels->firstWhere('slot_role', PoolLabel::SLOT_BACKUP1)->fqdn,
            $labels->firstWhere('slot_role', PoolLabel::SLOT_BACKUP2)->fqdn,
        ];
        $this->assertSame($predicted, $actual, 'landing exclusion must hold identically in dry-run and real run');
        foreach ($landingFqdns as $fqdn) {
            $label = PoolLabel::query()->where('fqdn', $fqdn)->firstOrFail();
            $this->assertSame(PoolLabel::STATE_RESERVE, $label->state, 'a landing label must stay RESERVE, never be activated');
        }

        // Backfill draws only from the one domain the cohort does not
        // use; that domain's earliest label is a landing name and
        // must be skipped there too.
        $service = new CohortAssignmentService(new LabelStateMachine());
        $backfilled = $service->backfillSlot($cohort, PoolLabel::SLOT_BACKUP2);
        $this->assertNotNull($backfilled, 'backfill must still find a non-landing reserve label');
        $this->assertNotContains($backfilled->fqdn, $landingFqdns, 'backfill must never activate a landing name');
    }
}
