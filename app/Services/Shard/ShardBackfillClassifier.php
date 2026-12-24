<?php

namespace App\Services\Shard;

/**
 * Shard B1 backfill classification rules (design-final-20261218 §5.1 + 修-1,
 * BRIEF-B1 §1.2). Pure functions only: no DB access, no writes. Used solely by
 * the shard:backfill console command (dry-run and real run share this path).
 *
 * This class is NOT the attribution service (that is B2). It decides, for the
 * one-off initial backfill, which target (shard_id, shard_kind) a stock row
 * would get; whether a row may actually be written (never overwrite an
 * existing attribution) is decided by canWriteUser()/canWriteServer() and
 * enforced again by the command's conditional UPDATE.
 */
final class ShardBackfillClassifier
{
    public const SHARD_ONE = 1;

    public const KIND_UNASSIGNED = 0;
    public const KIND_FORMAL = 1;
    public const KIND_TEMPORARY = 2;
    public const KIND_LEGACY = 3;

    // User categories
    public const U_PAID = 'paid_plan_3_5';
    public const U_TRIAL = 'trial_plan_4';
    public const U_LEGACY = 'legacy_plan_2';
    public const U_ADMIN = 'admin_plan_1';
    public const U_ENTERPRISE = 'enterprise_plan_6_7_untouched';
    public const U_PLAN_NULL = 'plan_null_pending';
    public const U_OTHER_PLAN = 'other_plan_pending';

    // Server categories
    public const S_LINE = 'line_shard_1';
    public const S_ENTERPRISE = 'enterprise_exclusive';
    public const S_AGENT_INFRA = 'agent_infrastructure';
    public const S_EXCLUDED_STAGING = 'excluded_staging';
    public const S_UNCLASSIFIED = 'unclassified_pending';

    /**
     * Plugin (browser extension) nodes delivered over the agent
     * channel (修-6 / F20).
     *
     * F-P-30-24 (partial, see the build record's conflict entry):
     * these three id sets are deployment-specific classification
     * data. They remain class constants because the B1/B3 ruling
     * record and its pinned tests treat the values as part of the
     * backfill contract for this deployment; each set can however
     * be overridden per deployment via its SUZU_SHARD_* env var
     * (comma-separated ids) through the accessors below, and all
     * internal classification paths read through those accessors.
     * Removing the defaults from source entirely is a chief-review
     * decision (it invalidates the pinned ruling tests).
     */
    public const AGENT_INFRA_SERVER_IDS = [52, 53, 54, 55];

    /**
     * B3 per-row final dispositions for the two stock rows B1 left
     * unclassified (chief-review-b1 items 4/5, discharged in B3;
     * see B3 BUILD-RECORD for the replica read-back):
     *
     *  - A disabled line node of the serving fleet — same nature
     *    as the delivered line nodes, only switched off, on a
     *    retired machine. Final classification: shard 1 (S_LINE).
     *    Were it re-enabled it would serve shard-1 users of its
     *    group.
     *  - A rehearsal node with no tier groups and no machine: the
     *    tier predicate can never deliver it. Final disposition:
     *    deliberately excluded, shard_id stays NULL by ruling
     *    (S_EXCLUDED_STAGING).
     *
     * (F-P-30-25: the per-row protocol/group/rate/machine details
     * and live stock counts that used to be spelled out here and
     * in the basis strings below were production inventory data;
     * they live in the B3 build record, not in source.)
     */
    public const LINE_RETIRED_SERVER_IDS = [15];
    public const STAGING_SERVER_IDS = [118];

    /** @return int[] agent-infrastructure server ids (env-overridable, F-P-30-24) */
    public static function agentInfraServerIds(): array
    {
        return self::idSetFromEnv('SUZU_SHARD_AGENT_INFRA_SERVER_IDS', self::AGENT_INFRA_SERVER_IDS);
    }

    /** @return int[] retired line server ids (env-overridable, F-P-30-24) */
    public static function lineRetiredServerIds(): array
    {
        return self::idSetFromEnv('SUZU_SHARD_LINE_RETIRED_SERVER_IDS', self::LINE_RETIRED_SERVER_IDS);
    }

    /** @return int[] staging server ids (env-overridable, F-P-30-24) */
    public static function stagingServerIds(): array
    {
        return self::idSetFromEnv('SUZU_SHARD_STAGING_SERVER_IDS', self::STAGING_SERVER_IDS);
    }

    /**
     * @param  int[]  $default
     * @return int[]
     */
    private static function idSetFromEnv(string $name, array $default): array
    {
        $raw = env($name);
        if (!is_string($raw) || trim($raw) === '') {
            return $default;
        }
        $ids = [];
        foreach (preg_split('/[\s,]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (!preg_match('/^[1-9][0-9]*$/', $token)) {
                throw new \InvalidArgumentException("{$name}: invalid server id token: {$token}");
            }
            $ids[(int) $token] = true;
        }
        $ids = array_keys($ids);
        sort($ids);
        return $ids;
    }

    /**
     * @return array{category: string, assign: bool, shard_id: ?int, kind: int, basis: string}
     */
    public static function classifyUser(?int $planId): array
    {
        return match (true) {
            $planId === 3 || $planId === 5 => self::assign(self::U_PAID, ShardAttributionService::PLAN_REQUIRED_KIND[3], '§5.1 plan 3/5 (含已过期) -> (1, 正式)'),
            $planId === 4 => self::assign(self::U_TRIAL, ShardAttributionService::PLAN_REQUIRED_KIND[4], '§5.1 plan 4 试用 -> (1, 临时)'),
            $planId === 2 => self::assign(self::U_LEGACY, ShardAttributionService::PLAN_REQUIRED_KIND[2], '§5.1 plan 2 遗留 -> (1, 遗留)'),
            $planId === 1 => self::assign(self::U_ADMIN, ShardAttributionService::PLAN_REQUIRED_KIND[1], '§5.1 plan 1 管理员 -> (1, 正式)'),
            $planId === 6 || $planId === 7 => self::keep(self::U_ENTERPRISE, '§5.1 plan 6/7 企业: shard 不动、不落审计'),
            $planId === null => self::keep(self::U_PLAN_NULL, '主线裁定#3: 归属只在首次付费时建立, plan_id 为 NULL 不回填, 列待裁'),
            default => self::keep(self::U_OTHER_PLAN, '施工单§1.2: 其他 plan_id 不自动处理, 逐个列入报告待裁'),
        };
    }

    /**
     * Only rows without any attribution may be written (INV-07 / INV-10 要件4).
     */
    public static function canWriteUser(?int $shardId, int $shardKind): bool
    {
        return $shardId === null && $shardKind === self::KIND_UNASSIGNED;
    }

    public static function isGroupEmpty(?int $groupId): bool
    {
        return $groupId === null || $groupId === 0;
    }

    /**
     * 修-1 special form ①: user group is an enterprise (STOCK/exclusive) group
     * while the plan is not an enterprise plan. Plan decides the identity branch.
     *
     * @param int[] $enterpriseGroupIds
     */
    public static function isEnterpriseGroupNonEnterprisePlan(?int $planId, ?int $groupId, array $enterpriseGroupIds): bool
    {
        return $groupId !== null && in_array($groupId, $enterpriseGroupIds, true)
            && !($planId === 6 || $planId === 7);
    }

    /**
     * @param int[]|string[]|null $groupIds  server.group_ids (decoded JSON)
     * @param int[] $enterpriseGroupIds
     * @param int[] $enterpriseServerIds     servers registered as enterprise inventory nodes
     * @param int[] $lineIds                 the pre-migration HTTP pull set
     * @return array{category: string, shard_id: ?int, basis: string}
     */
    public static function classifyServer(int $serverId, ?array $groupIds, array $enterpriseGroupIds, array $enterpriseServerIds, array $lineIds): array
    {
        $groups = array_map('intval', array_values($groupIds ?? []));
        $hitGroups = array_values(array_intersect($groups, $enterpriseGroupIds));
        $isAgent = in_array($serverId, self::agentInfraServerIds(), true);
        $isEnterprise = $hitGroups !== [] || in_array($serverId, $enterpriseServerIds, true);
        $isLine = in_array($serverId, $lineIds, true);

        if (in_array($serverId, self::stagingServerIds(), true)) {
            return ['category' => self::S_EXCLUDED_STAGING, 'shard_id' => null, 'basis' => 'B3 逐行裁定: 演练节点 (无 tier 组、未启用), 按裁定排除, 保持 NULL'];
        }
        if (in_array($serverId, self::lineRetiredServerIds(), true)) {
            return ['category' => self::S_LINE, 'shard_id' => self::SHARD_ONE, 'basis' => 'B3 逐行裁定: 停用线路节点, 与在役线路节点同性质 -> 1'];
        }
        if ($isLine && ($isAgent || $isEnterprise)) {
            throw new \DomainException("server {$serverId}: in the pre-migration line set but also classified as "
                . ($isAgent ? 'agent infrastructure' : 'enterprise exclusive') . ' - refusing to guess');
        }
        if ($isAgent) {
            return ['category' => self::S_AGENT_INFRA, 'shard_id' => null, 'basis' => '修-6/F20 插件节点 (agent 基础设施集), agent 通道交付, 保持 NULL'];
        }
        if ($isEnterprise) {
            $basis = $hitGroups !== []
                ? 'group_ids 含企业组 [' . implode(',', $hitGroups) . '], 保持 NULL'
                : '登记为企业库存节点 (suzu_enterprise_inventory_nodes), 保持 NULL';
            return ['category' => self::S_ENTERPRISE, 'shard_id' => null, 'basis' => $basis];
        }
        if ($isLine) {
            return ['category' => self::S_LINE, 'shard_id' => self::SHARD_ONE, 'basis' => '迁移前真实 HTTP 拉取集合成员 -> 1'];
        }
        return ['category' => self::S_UNCLASSIFIED, 'shard_id' => null, 'basis' => '不属迁移拉取集合、非企业、非插件节点: 保持 NULL, 未分类待裁'];
    }

    /**
     * @param int[] $hostedServerIds        all servers whose machine_id = this machine
     * @param array<int, string> $serverCategory server id => category
     * @return array{carries_enterprise: int, enterprise_server_ids: int[]}
     */
    public static function classifyMachine(array $hostedServerIds, array $serverCategory): array
    {
        $ent = [];
        foreach ($hostedServerIds as $id) {
            if (($serverCategory[$id] ?? null) === self::S_ENTERPRISE) {
                $ent[] = $id;
            }
        }
        sort($ent);
        return ['carries_enterprise' => $ent === [] ? 0 : 1, 'enterprise_server_ids' => $ent];
    }

    /**
     * Parse the line-id file content: integers separated by commas/whitespace,
     * '#' starts a comment. Rejects anything that is not a positive integer.
     *
     * @return int[] sorted, unique
     */
    public static function parseLineIds(string $content): array
    {
        $ids = [];
        foreach (preg_split('/\R/', $content) as $line) {
            $line = trim(preg_replace('/#.*/', '', $line));
            if ($line === '') {
                continue;
            }
            foreach (preg_split('/[\s,]+/', $line, -1, PREG_SPLIT_NO_EMPTY) as $token) {
                if (!preg_match('/^[1-9][0-9]*$/', $token)) {
                    throw new \InvalidArgumentException("invalid server id token: {$token}");
                }
                $ids[(int) $token] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids);
        return $ids;
    }

    private static function assign(string $category, int $kind, string $basis): array
    {
        return ['category' => $category, 'assign' => true, 'shard_id' => self::SHARD_ONE, 'kind' => $kind, 'basis' => $basis];
    }

    private static function keep(string $category, string $basis): array
    {
        return ['category' => $category, 'assign' => false, 'shard_id' => null, 'kind' => self::KIND_UNASSIGNED, 'basis' => $basis];
    }
}
