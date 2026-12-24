<?php

namespace Tests\Feature\Pool;

use App\Models\PoolLabel;
use App\Models\PoolLabelEvent;
use App\Models\PoolParentDomain;
use App\Models\User;
use App\Services\Pool\CohortAssignmentService;
use App\Services\Pool\LabelGenerator;
use App\Services\Pool\LabelStateMachine;
use App\Services\Pool\NullDnsProvisioner;
use App\Services\Pool\ReplenishmentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * S6 APK remote name list (GET /api/v1/user/pool/names).
 * All data fictional. Four states required by the brief:
 * assigned cohort / unassigned / other cohort invisible /
 * QUARANTINED label never issued.
 */
class ApkDistributionListTest extends TestCase
{
    use RefreshDatabase;

    private LabelStateMachine $sm;
    private CohortAssignmentService $cohorts;
    private ReplenishmentService $replenish;
    private array $domains = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sm = new LabelStateMachine();
        $this->cohorts = new CohortAssignmentService($this->sm);
        $this->replenish = new ReplenishmentService(new LabelGenerator(), new NullDnsProvisioner());
        $specs = [
            ['alpha-example.com', 'com'],
            ['bravo-example.net', 'net'],
            ['charlie-example.org', 'org'],
        ];
        foreach ($specs as [$domain, $tld]) {
            $this->domains[] = PoolParentDomain::create([
                'domain' => $domain,
                'tld' => $tld,
                'registrar' => 'RegistrarFake',
                'dns_provider' => 'DnsFake',
                'role' => PoolParentDomain::ROLE_IN_USE,
                'enabled' => true,
                'cert_fingerprint' => 'SHA256:fake-' . $domain,
                'key_ref' => 'keystore://' . $domain,
            ]);
        }
        foreach ($this->domains as $domain) {
            $this->replenish->evaluateDomain($domain, CarbonImmutable::parse('2026-12-19 10:00:00'));
        }
    }

    private function factoryUser(int $id): User
    {
        return User::forceCreate([
            'id' => $id,
            'email' => 's6-' . $id . '@example.test',
            'password' => bcrypt('password'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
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

    private function getNames(User $user)
    {
        $plain = $user->createToken('s6-apk-test')->plainTextToken;
        return $this->withToken($plain)->getJson('/api/v1/user/pool/names');
    }

    public function test_assigned_user_gets_only_own_cohort_labels_primary_first(): void
    {
        $cohortA = $this->cohorts->createCohort(range(9001, 9013), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $user = $this->factoryUser(9001);

        $response = $this->getNames($user);
        $response->assertOk();
        $response->assertJsonPath('data.status', 'ok');
        $response->assertJsonPath('data.cohort_id', $cohortA->id);

        $names = $response->json('data.names');
        // DB-06: the expected set is built from the cohort's label rows
        // filtered by the literal ACTIVE state in the test, not from the
        // same activeLabels() scope the endpoint's registry query uses.
        $expected = \App\Models\PoolLabel::where('cohort_id', $cohortA->id)
            ->where('state', 'ACTIVE')->pluck('fqdn')->all();
        $this->assertCount(3, $names);
        $this->assertEqualsCanonicalizing($expected, array_column($names, 'fqdn'));
        // PRIMARY first, every entry carries fqdn + slot_role + state.
        $this->assertSame(PoolLabel::SLOT_PRIMARY, $names[0]['slot_role']);
        foreach ($names as $entry) {
            $this->assertSame(PoolLabel::STATE_ACTIVE, $entry['state']);
            $this->assertArrayHasKey('fqdn', $entry);
            $this->assertArrayHasKey('slot_role', $entry);
        }
    }

    public function test_unassigned_user_gets_empty_set_with_explicit_status(): void
    {
        $this->cohorts->createCohort(range(9101, 9113), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $user = $this->factoryUser(9199); // no cohort membership

        $response = $this->getNames($user);
        $response->assertOk();
        $response->assertJsonPath('data.status', 'no_cohort');
        $response->assertJsonPath('data.cohort_id', null);
        $this->assertSame([], $response->json('data.names'));
    }

    public function test_other_cohort_labels_are_never_visible(): void
    {
        $cohortA = $this->cohorts->createCohort(range(9201, 9213), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $cohortB = $this->cohorts->createCohort(range(9301, 9313), CarbonImmutable::parse('2026-12-19 11:05:00'));
        $userA = $this->factoryUser(9201);

        $response = $this->getNames($userA);
        $response->assertOk();
        $issued = array_column($response->json('data.names'), 'fqdn');
        foreach ($cohortB->activeLabels()->pluck('fqdn')->all() as $foreign) {
            $this->assertNotContains($foreign, $issued);
        }
        $this->assertEqualsCanonicalizing(
            $cohortA->activeLabels()->pluck('fqdn')->all(),
            $issued
        );
    }

    public function test_quarantined_label_is_not_issued(): void
    {
        $cohort = $this->cohorts->createCohort(range(9401, 9413), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $primary = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();
        $this->assertNotNull($primary);
        $this->sm->transition(
            $primary,
            PoolLabel::STATE_QUARANTINED,
            PoolLabelEvent::ACTOR_SYSTEM,
            null,
            [],
            CarbonImmutable::parse('2026-12-19 12:00:00')
        );
        $user = $this->factoryUser(9401);

        $response = $this->getNames($user);
        $response->assertOk();
        $issued = array_column($response->json('data.names'), 'fqdn');
        $this->assertNotContains($primary->fqdn, $issued);
        $this->assertCount(2, $issued);
        foreach ($response->json('data.names') as $entry) {
            $this->assertSame(PoolLabel::STATE_ACTIVE, $entry['state']);
        }
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/v1/user/pool/names')->assertStatus(403);
    }

    // F-TP-15-03: credential-failure paths — a banned account, a
    // revoked token and a garbage token must all be refused, and none
    // of them may leak any cohort fqdn.
    public function test_banned_user_with_valid_token_is_rejected(): void
    {
        $cohort = $this->cohorts->createCohort(range(9501, 9513), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $user = $this->factoryUser(9501);
        $user->forceFill(['banned' => 1])->save();

        $response = $this->getNames($user);
        $response->assertStatus(403);
        foreach ($cohort->activeLabels()->pluck('fqdn')->all() as $fqdn) {
            $this->assertStringNotContainsString($fqdn, (string) $response->getContent());
        }
    }

    public function test_revoked_token_is_rejected(): void
    {
        $this->cohorts->createCohort(range(9601, 9613), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $user = $this->factoryUser(9601);
        $plain = $user->createToken('s6-apk-test')->plainTextToken;
        $user->tokens()->delete();

        $this->withToken($plain)->getJson('/api/v1/user/pool/names')->assertStatus(403);
    }

    public function test_garbage_token_is_rejected(): void
    {
        $this->withToken('not-a-real-token')->getJson('/api/v1/user/pool/names')->assertStatus(403);
    }
}
