<?php

namespace Tests\Feature\Shard;

use App\Models\ServerShard;
use App\Models\User;
use App\Services\ServerService;
use App\Services\Shard\ShardCompareExpectation;
use App\Services\Shard\ShardPhaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Shard B3 (predicate level): boundary switch wiring, the §1.2
 * identity branches of the dual-match predicate, the §3.5 shard
 * status matrix for existing subscribers, INV-03 fail-closed
 * states, and the shard:inspect F/G alignment classes.
 *
 * Replica-level evidence (frozen three-way comparison over the
 * full stock + real HTTP pulls) lives in the B3 evidence record;
 * this suite pins the branch semantics on constructed data,
 * including a constructed shard 2 (C17 reverse cases).
 */
class ShardB3BoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);

        $this->plan(1, 2);
        $this->plan(2, 1);
        $this->plan(3, 1);
        $this->plan(4, 1);
        $this->plan(5, 2);
        $this->plan(6, 5);
        $this->plan(7, 31);
    }

    // ---------------------------------------------------------------
    // Switch wiring
    // ---------------------------------------------------------------

    public function test_boundary_setting_defaults_off_and_reads_db_directly(): void
    {
        $phase = app(ShardPhaseService::class);
        $this->assertFalse($phase->boundaryEnabled());
        $this->assertSame('0', (string) DB::table('v2_settings')
            ->where('name', 'shard_boundary_enabled')->value('value'));

        DB::table('v2_settings')->where('name', 'shard_boundary_enabled')->update(['value' => '1']);
        $this->assertTrue($phase->boundaryEnabled());
    }

    public function test_boundary_off_short_circuits_predicate_and_scope(): void
    {
        // Legacy world: shard fields are ignored entirely.
        $this->shardRow(2, ServerShard::STATUS_SERVING);
        $s1 = $this->server(1, [1]);
        $s2 = $this->server(2, [1]);
        $unassigned = $this->userModel(3, ['group_id' => 1, 'shard_id' => null, 'shard_kind' => 0]);

        $ids = $this->availableIds($unassigned);
        $this->assertEqualsCanonicalizing([$s1, $s2], $ids, 'boundary off must be the legacy tier-only result');
    }

    // ---------------------------------------------------------------
    // Predicate branches (boundary on)
    // ---------------------------------------------------------------

    public function test_formal_user_gets_only_own_shard(): void
    {
        $this->boundaryOn();
        $this->shardRow(2, ServerShard::STATUS_SERVING);
        $mine = $this->server(1, [1]);
        $this->server(2, [1]); // same tier group, other shard
        $user = $this->userModel(3, ['group_id' => 1, 'shard_id' => 1, 'shard_kind' => 1]);

        $this->assertSame([$mine], $this->availableIds($user));
    }

    public function test_formal_user_on_second_shard_gets_that_shard(): void
    {
        $this->boundaryOn();
        $this->shardRow(2, ServerShard::STATUS_SERVING);
        $this->server(1, [2]);
        $theirs = $this->server(2, [2]);
        $user = $this->userModel(5, ['group_id' => 2, 'shard_id' => 2, 'shard_kind' => 1]);

        $this->assertSame([$theirs], $this->availableIds($user));
    }

    public function test_exit_only_shard_still_serves_existing_subscribers(): void
    {
        $this->boundaryOn();
        $this->shardRow(2, ServerShard::STATUS_EXIT_ONLY);
        $mine = $this->server(2, [1]);
        $user = $this->userModel(3, ['group_id' => 1, 'shard_id' => 2, 'shard_kind' => 1]);

        $this->assertSame([$mine], $this->availableIds($user), '§3.5: status 2 keeps serving stock');
    }

    public function test_unservable_shard_states_refuse(): void
    {
        $this->boundaryOn();
        $this->shardRow(2, ServerShard::STATUS_PREPARING);
        $this->shardRow(3, ServerShard::STATUS_DISABLED);
        $this->server(2, [1]);
        $this->server(3, [1]);

        $preparing = $this->userModel(3, ['group_id' => 1, 'shard_id' => 2, 'shard_kind' => 1]);
        $disabled = $this->userModel(3, ['group_id' => 1, 'shard_id' => 3, 'shard_kind' => 1]);
        $missing = $this->userModel(3, ['group_id' => 1, 'shard_id' => 99, 'shard_kind' => 1]);

        $this->assertSame([], $this->availableIds($preparing), 'status 0: no stock may be served');
        $this->assertSame([], $this->availableIds($disabled), 'status 3: residue is an anomaly, refuse');
        $this->assertSame([], $this->availableIds($missing), 'nonexistent shard: refuse (INV-03)');
    }

    public function test_illegal_attribution_states_refuse(): void
    {
        $this->boundaryOn();
        $this->server(1, [1]);
        $this->server(1, [2]);

        $cases = [
            'paid kind=0' => $this->userModel(3, ['group_id' => 1, 'shard_id' => null, 'shard_kind' => 0]),
            'paid shard NULL kind=1' => $this->userModel(3, ['group_id' => 1, 'shard_id' => null, 'shard_kind' => 1]),
            'paid kind=2 temporary' => $this->userModel(3, ['group_id' => 1, 'shard_id' => 1, 'shard_kind' => 2]),
            'paid kind=3 legacy' => $this->userModel(5, ['group_id' => 2, 'shard_id' => 1, 'shard_kind' => 3]),
            'trial kind=1 formal' => $this->userModel(4, ['group_id' => 1, 'shard_id' => 1, 'shard_kind' => 1]),
            'trial kind=0' => $this->userModel(4, ['group_id' => 1, 'shard_id' => null, 'shard_kind' => 0]),
            'legacy kind=1' => $this->userModel(2, ['group_id' => 1, 'shard_id' => 1, 'shard_kind' => 1]),
            'admin kind=0' => $this->userModel(1, ['group_id' => 2, 'shard_id' => null, 'shard_kind' => 0]),
        ];
        foreach ($cases as $label => $user) {
            $this->assertSame([], $this->availableIds($user), $label . ' must be refused (INV-03)');
        }
    }

    public function test_trial_and_legacy_and_admin_branches_serve_own_shard(): void
    {
        $this->boundaryOn();
        $this->shardRow(2, ServerShard::STATUS_SERVING);
        $g1 = $this->server(1, [1]);
        $this->server(2, [1]);

        $trial = $this->userModel(4, ['group_id' => 1, 'shard_id' => 1, 'shard_kind' => 2]);
        $legacy = $this->userModel(2, ['group_id' => 1, 'shard_id' => 1, 'shard_kind' => 3]);
        $this->assertSame([$g1], $this->availableIds($trial));
        $this->assertSame([$g1], $this->availableIds($legacy));

        $g2 = $this->server(1, [2]);
        $admin = $this->userModel(1, ['group_id' => 2, 'shard_id' => 1, 'shard_kind' => 1]);
        $this->assertSame([$g2], $this->availableIds($admin), 'admin self-view follows its formal attribution');
    }

    public function test_enterprise_branch_ignores_shard_fields(): void
    {
        $this->boundaryOn();
        // Enterprise-exclusive nodes carry shard_id NULL by design;
        // a same-group node hypothetically carrying a shard must not
        // change the enterprise result either: the branch never
        // consults shard fields (§1.2, exemption = enterprise identity).
        $exclusive = $this->server(null, [5]);
        $shared = $this->server(1, [5]);
        $enterprise = $this->userModel(6, ['group_id' => 5, 'shard_id' => 1, 'shard_kind' => 1]); // frozen attribution (§3.2)

        $this->assertEqualsCanonicalizing([$exclusive, $shared], $this->availableIds($enterprise));
    }

    public function test_plan_null_account_keeps_legacy_result(): void
    {
        $this->boundaryOn();
        $this->shardRow(2, ServerShard::STATUS_SERVING);
        $a = $this->server(1, [1]);
        $b = $this->server(2, [1]);
        // The stock forms are plan-NULL: outside the shard model
        // until first purchase (B1 ruling 1 / B2). Behaviour unchanged.
        $user = $this->userModel(null, ['group_id' => 1, 'shard_id' => null, 'shard_kind' => 0]);

        $this->assertEqualsCanonicalizing([$a, $b], $this->availableIds($user));
    }

    public function test_enterprise_nodes_never_leak_to_ordinary_users(): void
    {
        $this->boundaryOn();
        $this->server(null, [1, 5]); // enterprise-exclusive node that also lists a personal group
        $mine = $this->server(1, [1]);
        $user = $this->userModel(3, ['group_id' => 1, 'shard_id' => 1, 'shard_kind' => 1]);

        $this->assertSame([$mine], $this->availableIds($user),
            'a NULL-shard node must not be reached through the tier predicate by an ordinary user');
    }

    // ---------------------------------------------------------------
    // shard:inspect F/G alignment classes
    // ---------------------------------------------------------------

    public function test_inspect_reports_f_and_g_classes(): void
    {
        $this->shardRow(2, ServerShard::STATUS_PREPARING);
        $onPreparing = $this->user(3, ['group_id' => 1, 'shard_id' => 2, 'shard_kind' => 1]);
        $illegalCombo = $this->user(3, ['group_id' => 1, 'shard_id' => 1, 'shard_kind' => 2]);
        $trialWrongKind = $this->user(4, ['group_id' => 1, 'shard_id' => 1, 'shard_kind' => 1]);
        $frozenEnterprise = $this->user(6, ['group_id' => 5, 'shard_id' => 1, 'shard_kind' => 1]);

        Artisan::call('shard:inspect', ['--no-write' => true]);
        $out = Artisan::output();

        // The oracle is the id SET of each class, parsed out of the
        // report - never the list's exact formatting (separator
        // spacing or ordering are presentation details).
        $this->assertSame([$onPreparing], $this->extractClassIdList($out, 'F_users_on_preparing_shard'));
        $this->assertEqualsCanonicalizing(
            [$illegalCombo, $trialWrongKind],
            $this->extractClassIdList($out, 'G_illegal_plan_kind_combinations'),
            'G must list exactly the two illegal combos; the frozen enterprise attribution is legal (§3.2) and must not appear'
        );
        $this->assertNotContains($frozenEnterprise,
            $this->extractClassIdList($out, 'G_illegal_plan_kind_combinations'));
    }

    // ---------------------------------------------------------------
    // Three-way comparison expectation classifier (C16 third side)
    // ---------------------------------------------------------------

    public function test_expectation_classifier_dispositions(): void
    {
        $statuses = [1 => ServerShard::STATUS_SERVING, 2 => ServerShard::STATUS_DISABLED];

        // DB-06 golden: disposition values pinned as literals (was the
        // classifier's own constants), and the REJECT combos are
        // cross-checked below against the production predicate itself.
        $serve = 'serve_baseline';
        $reject = 'reject';

        $this->assertSame($serve, ShardCompareExpectation::classify(3, 1, 1, 1, $statuses)['disposition']);
        $this->assertSame($reject, ShardCompareExpectation::classify(3, 1, 2, 1, $statuses)['disposition'], 'disabled shard');
        $this->assertSame($reject, ShardCompareExpectation::classify(5, 2, null, 0, $statuses)['disposition'], 'kind=0');
        $this->assertSame($reject, ShardCompareExpectation::classify(3, 1, 99, 1, $statuses)['disposition'], 'missing shard');
        $this->assertSame($serve, ShardCompareExpectation::classify(6, 5, 1, 1, $statuses)['disposition'], 'enterprise');
        $this->assertSame($serve, ShardCompareExpectation::classify(4, 1, 1, 2, $statuses)['disposition'], 'trial');
        // 修-1 stock forms: classified, behaviour unchanged.
        $this->assertSame($serve, ShardCompareExpectation::classify(null, 8, null, 0, $statuses)['disposition'], '修-1 form 1');
        $this->assertSame($serve, ShardCompareExpectation::classify(null, null, null, 0, $statuses)['disposition'], '修-1 form 2');

        // DB-06 cross-check: the production predicate (ServerService)
        // must actually reject the three REJECT combos above — the
        // classifier alone agreeing with itself proves nothing.
        $this->boundaryOn();
        $this->shardRow(1, ServerShard::STATUS_SERVING);
        $this->shardRow(2, ServerShard::STATUS_DISABLED);
        $this->server(1, [1]);
        $disabledShardUser = $this->userModel(3, ['group_id' => 1, 'shard_id' => 2, 'shard_kind' => 1]);
        $this->assertSame([], $this->availableIds($disabledShardUser), 'production predicate: disabled shard');
        $kindZeroUser = $this->userModel(5, ['group_id' => 2, 'shard_id' => null, 'shard_kind' => 0]);
        $this->assertSame([], $this->availableIds($kindZeroUser), 'production predicate: kind=0');
        $missingShardUser = $this->userModel(3, ['group_id' => 1, 'shard_id' => 99, 'shard_kind' => 1]);
        $this->assertSame([], $this->availableIds($missingShardUser), 'production predicate: missing shard');
    }

    // ---------------------------------------------------------------
    // B1 ruling items 4/5: ruling-row final dispositions
    // ---------------------------------------------------------------

    public function test_classifier_final_dispositions_for_ruling_rows(): void
    {
        // The per-id ruling sets live in the production constants; the
        // test takes its ids from them at runtime instead of writing
        // production row ids (or replica-read row shapes) into the repo.
        $retiredIds = \App\Services\Shard\ShardBackfillClassifier::LINE_RETIRED_SERVER_IDS;
        $stagingIds = \App\Services\Shard\ShardBackfillClassifier::STAGING_SERVER_IDS;
        $this->assertNotEmpty($retiredIds, 'the line-retired ruling set must exist');
        $this->assertNotEmpty($stagingIds, 'the staging ruling set must exist');

        $rRetired = \App\Services\Shard\ShardBackfillClassifier::classifyServer($retiredIds[0], [2], [5, 31], [], [1, 5, 6]);
        $this->assertSame(\App\Services\Shard\ShardBackfillClassifier::S_LINE, $rRetired['category']);
        $this->assertSame(1, $rRetired['shard_id'], 'disabled line node belongs to shard 1');

        $rStaging = \App\Services\Shard\ShardBackfillClassifier::classifyServer($stagingIds[0], [], [5, 31], [], [1, 5, 6]);
        $this->assertSame(\App\Services\Shard\ShardBackfillClassifier::S_EXCLUDED_STAGING, $rStaging['category']);
        $this->assertNull($rStaging['shard_id'], 'staging rehearsal node stays NULL by ruling');

        // A genuinely unknown row still lands in unclassified_pending:
        // the two dispositions are per-id rulings, not blanket rules.
        $unknownId = max(array_merge($retiredIds, $stagingIds)) + 999;
        $rOther = \App\Services\Shard\ShardBackfillClassifier::classifyServer($unknownId, [2], [5, 31], [], [1, 5, 6]);
        $this->assertSame(\App\Services\Shard\ShardBackfillClassifier::S_UNCLASSIFIED, $rOther['category']);
    }

    // ---------------------------------------------------------------
    // Helpers (B2 conventions)
    // ---------------------------------------------------------------

    private function boundaryOn(): void
    {
        DB::table('v2_settings')->where('name', 'shard_boundary_enabled')->update(['value' => '1']);
    }

    /** @return int[] */
    private function availableIds(User $user): array
    {
        $ids = array_map(fn ($s) => (int) $s['id'], ServerService::getAvailableServers($user->fresh()));
        sort($ids);
        return $ids;
    }

    /** @return int[] sorted member ids of one inspect class */
    private function extractClassIdList(string $out, string $name): array
    {
        if (!preg_match('/' . $name . '=\d+ ids=\[([^\]]*)\]/', $out, $m)) {
            return [];
        }
        $ids = array_map('intval', array_filter(array_map('trim', explode(',', $m[1])), fn ($v) => $v !== ''));
        sort($ids);
        return $ids;
    }

    private function plan(int $id, int $groupId): void
    {
        \App\Models\Plan::forceCreate([
            'id' => $id,
            'group_id' => $groupId,
            'transfer_enable' => 200,
            'name' => 'b3-plan-' . $id,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'sell' => 1,
            'prices' => [\App\Models\Plan::PERIOD_MONTHLY => 29],
            'reset_traffic_method' => \App\Models\Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
        ]);
    }

    private function shardRow(int $id, int $status): void
    {
        // DB-06 rework: the B1 migration seeds shard id=1 (code g1,
        // SERVING) itself, so a bare insert of id=1 violates the unique
        // key. Clear any existing row first: seeding is idempotent and
        // the file stays green on repeated runs.
        DB::table('v2_server_shard')->where('id', $id)->delete();
        DB::table('v2_server_shard')->insert([
            'id' => $id, 'name' => '组别 ' . $id, 'code' => 'g' . $id,
            'status' => $status, 'capacity' => 100,
            'subscribe_hosts' => null, 'remark' => 'b3 test',
            'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    private function server(?int $shardId, array $groups): int
    {
        static $seq = 2000;
        $seq++;
        DB::table('v2_server')->insert([
            'id' => $seq, 'type' => 'vless', 'name' => 'b3-s-' . $seq,
            'host' => 'h' . $seq . '.example.invalid', 'port' => '443', 'server_port' => 443,
            'group_ids' => json_encode(array_map('strval', $groups)),
            'rate' => 1, 'show' => 1, 'enabled' => 1, 'machine_id' => null,
            'shard_id' => $shardId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return $seq;
    }

    private function user(?int $plan, array $extra = []): int
    {
        static $n = 0;
        $n++;
        return (int) DB::table('v2_user')->insertGetId(array_merge([
            'email' => "b3-{$n}-" . uniqid() . '@example.invalid',
            'password' => bcrypt('x'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'plan_id' => $plan,
            'group_id' => 1,
            'transfer_enable' => 1099511627776,
            'expired_at' => time() + 86400,
            'banned' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ], $extra));
    }

    private function userModel(?int $plan, array $extra = []): User
    {
        return User::find($this->user($plan, $extra));
    }
}
