<?php

namespace App\Console\Commands;

use App\Services\ServerService;
use App\Services\Shard\ShardBackfillClassifier as C;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shard B1 initial attribution backfill - the INV-10 controlled exception.
 *
 * RESTRICTED USE: only for the initial backfill and for controlled data repair
 * inside the migration window. It is NOT a business entry point: no HTTP
 * route, no scheduler entry, no service API calls it. After B2 ships, every
 * business repair must go through the attribution service (INV-02 / N03).
 *
 * Static-scan whitelist entry: this file (handle() -> applyUsers()) is the only
 * new code point allowed to write v2_user.shard_id / v2_user.shard_kind.
 *
 * Five requirements (contract INV-10, BRIEF-B1 §1.2):
 *  1. restricted use (above); no route/scheduler wiring;
 *  2. every real user change writes one v2_user_shard_log row
 *     (reason=backfill, order_id=NULL, actor=<operator from --actor>, from/to
 *     filled) in the same transaction; server/machine changes are listed row
 *     by row in the report;
 *  3. re-entrant: a second run changes nothing;
 *  4. never overwrites: users are written only when shard_kind=0 AND
 *     shard_id IS NULL, servers/machines only when shard_id IS NULL - enforced
 *     by a conditional UPDATE, so concurrent or repeated runs cannot overwrite;
 *  5. this file is the whitelist entry (see above).
 *
 * --dry-run is read-only and uses exactly the same classification path.
 * Writes go through the query builder (no Eloquent events/observers fire).
 */
class ShardBackfill extends Command
{
    // F-P-02-37: the deployment-specific plan-id sets used by this
    // command live in exactly one named place here instead of being
    // scattered as literals through the classification/report code.
    // The classification rules themselves (which plan maps to which
    // category/kind) are owned by ShardBackfillClassifier; these sets
    // must be kept in step with it. No individual production server
    // id is named in this command: the retired-line set is
    // ShardBackfillClassifier::LINE_RETIRED_SERVER_IDS.
    private const ENTERPRISE_PLAN_IDS = [6, 7];
    private const KNOWN_NON_ENTERPRISE_PLAN_IDS = [1, 3, 4, 5];

    protected $signature = 'shard:backfill
        {--dry-run : Read-only: print the full classification report, write nothing}
        {--line-ids-file= : File with the v2_server ids of the in-service lines (the 429 HTTP pull set taken before migration)}
        {--reference-user= : Optional user id whose current authorisation (ServerService::getAvailableServers) is compared with the line set (report only)}
        {--actor= : Operator identity recorded in the v2_user_shard_log audit rows (required for non-dry-run; F-P-02-36)}
        {--force : Skip the confirmation prompt for a non-dry-run (explicit opt-in for scripted runs; F-P-02-36)}';

    protected $description = 'Shard B1: one-off initial shard attribution backfill (INV-10 controlled exception; migration window only, not a business entry point)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        try {
            $this->preflight();
            $lineIds = $this->loadLineIds();
        } catch (\Throwable $e) {
            $this->error('ABORT: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->p('== shard:backfill mode=' . ($dry ? 'DRY-RUN (read-only)' : 'RUN') . ' at ' . date('Y-m-d H:i:s T'));

        try {
            $entGroups = $this->enterpriseGroups();
            $userPlan = $this->planUsers($entGroups);
            $serverPlan = $this->planServers($entGroups, $lineIds);
            $machinePlan = $this->planMachines($serverPlan['category']);
        } catch (\DomainException $e) {
            $this->error('ABORT: ' . $e->getMessage());
            return self::FAILURE;
        }

        if ($dry) {
            $this->p('');
            $this->p('== DRY-RUN: no row written');
            return self::SUCCESS;
        }

        // F-P-02-36: a non-dry-run writes shard attribution for every
        // user/server/machine. It must not run on a bare invocation
        // (e.g. a forgotten --dry-run in a production window): require
        // an explicit operator identity for the audit rows, plus
        // --force for scripted runs or an interactive confirmation.
        $actor = trim((string) $this->option('actor'));
        if ($actor === '') {
            $this->error('ABORT: non-dry-run requires an explicit --actor=<operator> (recorded in the audit rows).');
            return self::FAILURE;
        }
        if (!$this->option('force')
            && (!$this->input->isInteractive() || !$this->confirm('shard:backfill 即将真实落库全量分片归属（非 dry-run），确认继续？'))) {
            $this->error('ABORT: non-dry-run requires --force (scripted runs) or an interactive confirmation.');
            return self::FAILURE;
        }
        $this->p("actor={$actor}");

        $u = $this->applyUsers($userPlan, $actor);
        $s = $this->applyServers($serverPlan['rows']);
        $m = $this->applyMachines($machinePlan);
        $this->p('');
        $this->p('== 写入结果');
        $this->p("users changed={$u['changed']} audit_rows_written={$u['audit']} lost_race_skipped={$u['raced']}");
        $this->p("servers changed={$s['changed']} ids=[" . implode(',', $s['ids']) . ']');
        $this->p("machines changed={$m['changed']} ids=[" . implode(',', $m['ids']) . ']');
        return self::SUCCESS;
    }

    private function preflight(): void
    {
        foreach (['v2_server_shard', 'v2_user_shard_log'] as $t) {
            if (!Schema::hasTable($t)) {
                throw new \RuntimeException("table {$t} missing - run migrations first");
            }
        }
        foreach ([['v2_user', 'shard_id'], ['v2_user', 'shard_kind'], ['v2_server', 'shard_id'],
                  ['v2_server_machine', 'shard_id'], ['v2_server_machine', 'carries_enterprise']] as [$t, $c]) {
            if (!Schema::hasColumn($t, $c)) {
                throw new \RuntimeException("column {$t}.{$c} missing - run migrations first");
            }
        }
        if (!DB::table('v2_server_shard')->where('id', C::SHARD_ONE)->exists()) {
            throw new \RuntimeException('v2_server_shard row id=1 missing');
        }
    }

    /** @return int[] */
    private function loadLineIds(): array
    {
        $file = $this->option('line-ids-file');
        if (!$file || !is_readable($file)) {
            throw new \RuntimeException('--line-ids-file is required and must be readable');
        }
        $ids = C::parseLineIds((string) file_get_contents($file));
        if ($ids === []) {
            throw new \RuntimeException('line id file is empty');
        }
        $known = DB::table('v2_server')->whereIn('id', $ids)->pluck('id')->map(fn ($v) => (int) $v)->all();
        $missing = array_values(array_diff($ids, $known));
        if ($missing !== []) {
            throw new \RuntimeException('line ids not found in v2_server: ' . implode(',', $missing));
        }
        return $ids;
    }

    /** @return int[] */
    private function enterpriseGroups(): array
    {
        $fromPlans = DB::table('v2_plan')->whereIn('id', self::ENTERPRISE_PLAN_IDS)->whereNotNull('group_id')
            ->pluck('group_id')->map(fn ($v) => (int) $v)->all();
        $fromKits = Schema::hasTable('suzu_enterprise_inventory_kits')
            ? DB::table('suzu_enterprise_inventory_kits')->whereNotNull('stock_group_id')
                ->pluck('stock_group_id')->map(fn ($v) => (int) $v)->all()
            : [];
        $fromFulfil = Schema::hasTable('suzu_machine_fulfillments')
            ? DB::table('suzu_machine_fulfillments')->whereNotNull('group_id')
                ->pluck('group_id')->map(fn ($v) => (int) $v)->all()
            : [];
        $set = array_values(array_unique(array_merge($fromPlans, $fromKits, $fromFulfil)));
        sort($set);

        $byName = DB::table('v2_server_group')
            ->where(fn ($q) => $q->where('name', 'like', '[STOCK]%')->orWhere('name', 'like', '[ENT]%'))
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
        sort($byName);

        $this->p('');
        $this->p('== 企业组集合（结构化来源）');
        $this->p('plan ' . implode('/', self::ENTERPRISE_PLAN_IDS) . ' 的 group_id: [' . implode(',', $fromPlans) . ']');
        $this->p('suzu_enterprise_inventory_kits.stock_group_id: ' . count($fromKits) . ' 个 [' . implode(',', $fromKits) . ']');
        $this->p('suzu_machine_fulfillments.group_id: [' . implode(',', $fromFulfil) . ']');
        $this->p('合并企业组集合: ' . count($set) . ' 个 [' . implode(',', $set) . ']');
        $this->p('交叉核对 v2_server_group 名称前缀 [STOCK]/[ENT]: ' . count($byName) . ' 个; 名称有而结构化无: ['
            . implode(',', array_diff($byName, $set)) . ']; 结构化有而名称无: [' . implode(',', array_diff($set, $byName)) . ']');
        return $set;
    }

    /** @param int[] $entGroups */
    private function planUsers(array $entGroups): array
    {
        $now = time();
        // F-P-02-39: stream the user table in chunks instead of
        // hydrating every row before classification starts.
        $rows = DB::table('v2_user')->orderBy('id')
            ->select(['id', 'plan_id', 'group_id', 'expired_at', 'shard_id', 'shard_kind'])
            ->lazy(500);

        $total = 0;
        $plan = [];
        $byPlan = [];
        $byCategory = [];
        $groupDist = [];
        $special1 = [];
        $special2 = [];
        $skipped = [];
        $trialActive = 0;
        $trialExpired = 0;

        foreach ($rows as $r) {
            $total++;
            $planId = $r->plan_id === null ? null : (int) $r->plan_id;
            $groupId = $r->group_id === null ? null : (int) $r->group_id;
            $curShard = $r->shard_id === null ? null : (int) $r->shard_id;
            $curKind = (int) $r->shard_kind;
            $c = C::classifyUser($planId);
            $writable = C::canWriteUser($curShard, $curKind);
            $action = !$c['assign'] ? 'untouched' : ($writable ? 'assign' : 'skip_already_attributed');

            $pk = $planId === null ? 'NULL' : (string) $planId;
            $byPlan[$pk] = ($byPlan[$pk] ?? 0) + 1;
            $byCategory[$c['category']][] = (int) $r->id;
            $gk = C::isGroupEmpty($groupId) ? '空(NULL/0)' : (string) $groupId;
            $groupDist[$gk] = ($groupDist[$gk] ?? 0) + 1;

            if ($c['category'] === C::U_TRIAL) {
                ($r->expired_at === null || (int) $r->expired_at > $now) ? $trialActive++ : $trialExpired++;
            }
            if ($action === 'skip_already_attributed') {
                $skipped[] = "user {$r->id} plan={$pk} 现有(shard_id=" . ($curShard ?? 'NULL') . ", kind={$curKind}) -> 跳过";
            }
            $target = $c['assign'] ? '(1, ' . $c['kind'] . ')' : '不写(保持 shard_id=' . ($curShard ?? 'NULL') . ", kind={$curKind})";
            if (C::isEnterpriseGroupNonEnterprisePlan($planId, $groupId, $entGroups)) {
                $special1[] = "user {$r->id} plan_id={$pk} group_id={$groupId} 所赋={$target} 动作={$action} 依据: plan 决定身份分支(设计§5.1/§3.2); {$c['basis']}; 不改 group_id";
            }
            if (C::isGroupEmpty($groupId)) {
                $note = in_array($planId, self::KNOWN_NON_ENTERPRISE_PLAN_IDS, true)
                    ? '其档位谓词因 group_id 为空仍为空集，与现行行为一致，属设计 §1.2 fail-closed 的真实对象，登记待后续处置'
                    : (in_array($planId, self::ENTERPRISE_PLAN_IDS, true) ? '企业行不动' : '按 plan 口径不回填');
                $special2[] = "user {$r->id} plan_id={$pk} group_id=" . ($groupId ?? 'NULL') . " 所赋={$target} 动作={$action} 依据: {$c['basis']}; {$note}; 不改 group_id、不落异常队列";
            }
            if ($action === 'assign') {
                $plan[] = ['id' => (int) $r->id, 'kind' => $c['kind']];
            }
        }

        $this->p('');
        $this->p('== 用户');
        $this->p("users 总数={$total}");
        $this->p('按 plan_id 计数: ' . $this->kv($byPlan));
        $this->p('group 分布基线（回填前实测）: ' . $this->kv($groupDist) . ' 合计=' . array_sum($groupDist));
        $this->p('plan -> 目标归属 计数表:');
        $labels = [
            C::U_ADMIN => 'plan 1 管理员 -> (1, kind=1)',
            C::U_PAID => 'plan 3/5 -> (1, kind=1)',
            C::U_TRIAL => 'plan 4 试用 -> (1, kind=2)',
            C::U_LEGACY => 'plan 2 遗留 -> (1, kind=3)',
            C::U_ENTERPRISE => 'plan 6/7 企业 -> 不动',
            C::U_PLAN_NULL => 'plan_id 为 NULL -> 不动, 待裁',
            C::U_OTHER_PLAN => '其他 plan_id -> 不动, 待裁',
        ];
        $sum = 0;
        foreach ($labels as $cat => $label) {
            $n = count($byCategory[$cat] ?? []);
            $sum += $n;
            $this->p(sprintf('  %-34s %d', $label, $n));
        }
        $k1 = count($byCategory[C::U_ADMIN] ?? []) + count($byCategory[C::U_PAID] ?? []);
        $this->p("  目标 kind=1: {$k1}；kind=2: " . count($byCategory[C::U_TRIAL] ?? []) . '；kind=3: ' . count($byCategory[C::U_LEGACY] ?? [])
            . '；企业不动: ' . count($byCategory[C::U_ENTERPRISE] ?? []) . '；待裁: ' . (count($byCategory[C::U_PLAN_NULL] ?? []) + count($byCategory[C::U_OTHER_PLAN] ?? [])));
        $this->p("  分类合计={$sum} 对平 users 总数={$total}: " . ($sum === $total ? 'OK' : 'MISMATCH'));
        $this->p("plan 4 试用分列: 未过期={$trialActive} 已过期={$trialExpired}");
        $this->p('本次将写入(assign)人数=' . count($plan) . '；已有归属跳过=' . count($skipped));
        foreach ($skipped as $line) {
            $this->p('  ' . $line);
        }
        $this->p('plan_id 为 NULL 待裁: ' . count($byCategory[C::U_PLAN_NULL] ?? []) . ' 人 user id=[' . implode(',', $byCategory[C::U_PLAN_NULL] ?? []) . ']');
        $this->p('其他 plan_id 待裁: ' . count($byCategory[C::U_OTHER_PLAN] ?? []) . ' 人 user id=[' . implode(',', $byCategory[C::U_OTHER_PLAN] ?? []) . ']');
        $this->p('特殊形态① group_id=企业组 而 plan 非企业档: ' . count($special1) . ' 例');
        foreach ($special1 as $line) {
            $this->p('  ' . $line);
        }
        $this->p('特殊形态② group_id 为空: ' . count($special2) . ' 例');
        foreach ($special2 as $line) {
            $this->p('  ' . $line);
        }
        return $plan;
    }

    /** @param int[] $entGroups @param int[] $lineIds */
    private function planServers(array $entGroups, array $lineIds): array
    {
        $entServers = Schema::hasTable('suzu_enterprise_inventory_nodes')
            ? DB::table('suzu_enterprise_inventory_nodes')->pluck('server_id')->map(fn ($v) => (int) $v)->all()
            : [];
        $servers = DB::table('v2_server')->orderBy('id')
            ->get(['id', 'group_ids', 'enabled', 'show', 'machine_id', 'type', 'shard_id']);

        $this->p('');
        $this->p('== 服务器');
        $this->p('429 迁移前 HTTP 拉取集合(line set): ' . count($lineIds) . ' 个 [' . implode(',', $lineIds) . ']');
        $this->referenceCheck($lineIds);

        $rows = [];
        $category = [];
        $counts = [];
        $this->p('id | group_ids | enabled | show | machine_id | 分类 | 目标shard_id | 现shard_id | 动作 | 依据');
        foreach ($servers as $s) {
            $groups = json_decode((string) $s->group_ids, true);
            $c = C::classifyServer((int) $s->id, is_array($groups) ? $groups : [], $entGroups, $entServers, $lineIds);
            $cur = $s->shard_id === null ? null : (int) $s->shard_id;
            $action = $c['shard_id'] === null ? 'keep_null' : ($cur === null ? 'set_1' : 'skip_already_set');
            $category[(int) $s->id] = $c['category'];
            $counts[$c['category']] = ($counts[$c['category']] ?? 0) + 1;
            if ($action === 'set_1') {
                $rows[] = (int) $s->id;
            }
            $this->p(sprintf('%d | %s | %d | %d | %s | %s | %s | %s | %s | %s', $s->id, $s->group_ids, $s->enabled, $s->show,
                $s->machine_id ?? 'NULL', $c['category'], $c['shard_id'] ?? 'NULL', $cur ?? 'NULL', $action, $c['basis']));
        }
        $total = $servers->count();
        $sum = array_sum($counts);
        $this->p('分类计数: ' . $this->kv($counts) . " 合计={$sum} 对平 v2_server 行数={$total}: " . ($sum === $total ? 'OK' : 'MISMATCH'));
        $target1 = array_keys(array_filter($category, fn ($v) => $v === C::S_LINE));
        $this->p('目标 shard_id=1 的 id 集合: ' . count($target1) . ' 个 [' . implode(',', $target1) . ']');
        $this->p('与 429 拉取集合逐 id 一致: ' . ($target1 === $lineIds ? 'YES' : 'NO'));
        if ($target1 !== $lineIds) {
            // F-B3-01 annotation (B5): a NO here is EXPECTED once the
            // adjudicated non-serving line nodes are classified into
            // shard 1 - the target set is the pull set plus those
            // nodes (B3 adjudication: a disabled line node on a
            // retired machine - the LINE_RETIRED_SERVER_IDS set in
            // the classifier - is S_LINE/shard 1 but can never appear
            // in a live pull). Print the difference WITH the
            // classifier category of each differing id, so a reader
            // can tell the adjudicated difference from a real one
            // instead of reading a bare NO as a failure.
            $fmt = fn (array $ids) => implode(',', array_map(
                fn ($id) => $id . '(' . ($category[$id] ?? '?') . ')', $ids));
            $this->p('  差集注记(F-B3-01): 目标集多于拉取集=[' . $fmt(array_values(array_diff($target1, $lineIds)))
                . ']; 拉取集多于目标集=[' . $fmt(array_values(array_diff($lineIds, $target1)))
                . ']; 前者若仅含已裁定的非在役 line 节点即为预期差异, 其余差异为真实不一致');
        }
        $unc = array_keys(array_filter($category, fn ($v) => $v === C::S_UNCLASSIFIED));
        $this->p('未分类待裁: ' . count($unc) . ' 行 [' . implode(',', $unc) . ']');
        $this->p('本次将写入 shard_id=1: ' . count($rows) . ' 行');
        return ['rows' => $rows, 'category' => $category];
    }

    /** @param int[] $lineIds */
    private function referenceCheck(array $lineIds): void
    {
        $ref = $this->option('reference-user');
        if ($ref === null || $ref === '') {
            return;
        }
        $user = User::find((int) $ref);
        if (!$user) {
            $this->p("参照用户 {$ref}: 不存在（仅报告，不影响分类）");
            return;
        }
        try {
            $ids = array_map(fn ($s) => (int) $s['id'], ServerService::getAvailableServers($user));
            sort($ids);
            $this->p("参照用户 {$ref} 当前授权点 getAvailableServers: " . count($ids) . ' 个; 与 line set 差: 多['
                . implode(',', array_diff($ids, $lineIds)) . '] 少[' . implode(',', array_diff($lineIds, $ids)) . ']');
        } catch (\Throwable $e) {
            $this->p("参照用户 {$ref}: 计算失败（仅报告）: " . get_class($e));
        }
    }

    /** @param array<int, string> $serverCategory */
    private function planMachines(array $serverCategory): array
    {
        $machines = DB::table('v2_server_machine')->orderBy('id')->get(['id', 'shard_id', 'carries_enterprise']);
        $hosted = [];
        foreach (DB::table('v2_server')->whereNotNull('machine_id')->orderBy('id')->get(['id', 'machine_id']) as $s) {
            $hosted[(int) $s->machine_id][] = (int) $s->id;
        }
        $plan = [];
        $carry = 0;
        $this->p('');
        $this->p('== 机器');
        $this->p('machine id | 所载服务器数 | carries_enterprise(判定) | 依据(所载企业服务器 id) | 现(shard_id, carries) | 动作');
        foreach ($machines as $m) {
            $c = C::classifyMachine($hosted[(int) $m->id] ?? [], $serverCategory);
            $carry += $c['carries_enterprise'];
            $cur = $m->shard_id === null ? null : (int) $m->shard_id;
            $action = $cur === null ? 'set' : 'skip_already_set';
            if ($cur !== null && (int) $m->carries_enterprise !== $c['carries_enterprise']) {
                $action .= ' (现值与判定不符, 不改写, 待裁)';
            }
            if ($cur === null) {
                $plan[] = ['id' => (int) $m->id, 'carries' => $c['carries_enterprise']];
            }
            $this->p(sprintf('%d | %d | %d | %s | (%s, %d) | %s', $m->id, count($hosted[(int) $m->id] ?? []), $c['carries_enterprise'],
                $c['enterprise_server_ids'] === [] ? '无' : '[' . implode(',', $c['enterprise_server_ids']) . ']',
                $cur ?? 'NULL', (int) $m->carries_enterprise, $action));
        }
        $this->p('机器总数=' . $machines->count() . ' 目标全部 shard_id=1；carries_enterprise=1 判定台数=' . $carry
            . '（设计 §2.4 记 9 台，仅作对照，按实测报告）');
        return $plan;
    }

    /** INV-10 whitelist: the only new write point for v2_user.shard_id / shard_kind. */
    private function applyUsers(array $plan, string $actor = 'system'): array
    {
        $changed = 0;
        $audit = 0;
        $raced = 0;
        foreach ($plan as $p) {
            DB::transaction(function () use ($p, $actor, &$changed, &$audit, &$raced) {
                $n = DB::table('v2_user')
                    ->where('id', $p['id'])
                    ->whereNull('shard_id')
                    ->where('shard_kind', C::KIND_UNASSIGNED)
                    ->update(['shard_id' => C::SHARD_ONE, 'shard_kind' => $p['kind']]);
                if ($n !== 1) {
                    $raced++;
                    return;
                }
                DB::table('v2_user_shard_log')->insert([
                    'user_id' => $p['id'],
                    'from_shard_id' => null,
                    'to_shard_id' => C::SHARD_ONE,
                    'from_kind' => C::KIND_UNASSIGNED,
                    'to_kind' => $p['kind'],
                    'reason' => 'backfill',
                    'order_id' => null,
                    'actor' => $actor,
                    'created_at' => time(),
                ]);
                $changed++;
                $audit++;
            });
        }
        return ['changed' => $changed, 'audit' => $audit, 'raced' => $raced];
    }

    private function applyServers(array $ids): array
    {
        // F-P-02-38: one transaction for the whole server set (the
        // user path above already transacts per user); an interrupted
        // run must not leave a half-applied server/machine state that
        // the report counts cannot be reconciled against.
        $done = [];
        DB::transaction(function () use ($ids, &$done) {
            foreach ($ids as $id) {
                $n = DB::table('v2_server')->where('id', $id)->whereNull('shard_id')->update(['shard_id' => C::SHARD_ONE]);
                if ($n === 1) {
                    $done[] = $id;
                    $this->p("server {$id}: shard_id NULL -> 1");
                }
            }
        });
        return ['changed' => count($done), 'ids' => $done];
    }

    private function applyMachines(array $plan): array
    {
        // F-P-02-38: one transaction for the whole machine set, as
        // with applyServers above.
        $done = [];
        DB::transaction(function () use ($plan, &$done) {
            foreach ($plan as $p) {
                $n = DB::table('v2_server_machine')->where('id', $p['id'])->whereNull('shard_id')
                    ->update(['shard_id' => C::SHARD_ONE, 'carries_enterprise' => $p['carries']]);
                if ($n === 1) {
                    $done[] = $p['id'];
                    $this->p("machine {$p['id']}: shard_id NULL -> 1, carries_enterprise -> {$p['carries']}");
                }
            }
        });
        return ['changed' => count($done), 'ids' => $done];
    }

    private function kv(array $a): string
    {
        $parts = [];
        foreach ($a as $k => $v) {
            $parts[] = "{$k}={$v}";
        }
        return implode(' ', $parts);
    }

    private function p(string $line): void
    {
        $this->line($line);
    }
}
