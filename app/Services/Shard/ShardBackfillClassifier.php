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

    /** Plugin (browser extension) nodes delivered over the agent channel (修-6 / F20). */
    public const AGENT_INFRA_SERVER_IDS = [52, 53, 54, 55];

    /**
     * B3 per-row final dispositions for the two stock rows B1 left
     * unclassified (chief-review-b1 items 4/5, discharged in B3;
     * replica rows read back 2026-12-18, see B3 BUILD-RECORD):
     *
     *  - Server 15: vless, group_ids ["2"], rate 3, enabled=0,
     *    show=1, machine 19 (retired). A disabled line node of the
     *    serving fleet - same nature as the 44 delivered line
     *    nodes, only switched off. Final classification: shard 1
     *    (S_LINE). Were it re-enabled it would serve shard-1
     *    group-2 users.
     *  - Server 118: "BF-STAGING central-cert rehearsal (keep)",
     *    group_ids [], enabled=0, show=0, no machine. A rehearsal
     *    node with no tier groups: the tier predicate can never
     *    deliver it. Final disposition: deliberately excluded,
     *    shard_id stays NULL by ruling (S_EXCLUDED_STAGING).
     */
    public const LINE_RETIRED_SERVER_IDS = [15];
    public const STAGING_SERVER_IDS = [118];

    /**
     * @return array{category: string, assign: bool, shard_id: ?int, kind: int, basis: string}
     */
    public static function classifyUser(?int $planId): array
    {
        return match (true) {
            $planId === 3 || $planId === 5 => self::assign(self::U_PAID, self::KIND_FORMAL, '§5.1 plan 3/5 (含已过期) -> (1, 正式)'),
            $planId === 4 => self::assign(self::U_TRIAL, self::KIND_TEMPORARY, '§5.1 plan 4 试用 -> (1, 临时)'),
            $planId === 2 => self::assign(self::U_LEGACY, self::KIND_LEGACY, '§5.1 plan 2 遗留 -> (1, 遗留)'),
            $planId === 1 => self::assign(self::U_ADMIN, self::KIND_FORMAL, '§5.1 plan 1 管理员 -> (1, 正式)'),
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
     * @param int[] $lineIds                 the 429 HTTP pull set
     * @return array{category: string, shard_id: ?int, basis: string}
     */
    public static function classifyServer(int $serverId, ?array $groupIds, array $enterpriseGroupIds, array $enterpriseServerIds, array $lineIds): array
    {
        $groups = array_map('intval', array_values($groupIds ?? []));
        $hitGroups = array_values(array_intersect($groups, $enterpriseGroupIds));
        $isAgent = in_array($serverId, self::AGENT_INFRA_SERVER_IDS, true);
        $isEnterprise = $hitGroups !== [] || in_array($serverId, $enterpriseServerIds, true);
        $isLine = in_array($serverId, $lineIds, true);

        if (in_array($serverId, self::STAGING_SERVER_IDS, true)) {
            return ['category' => self::S_EXCLUDED_STAGING, 'shard_id' => null, 'basis' => 'B3 逐行裁定: BF-STAGING 演练节点 (group_ids 空、enabled=0), 按裁定排除, 保持 NULL'];
        }
        if (in_array($serverId, self::LINE_RETIRED_SERVER_IDS, true)) {
            return ['category' => self::S_LINE, 'shard_id' => self::SHARD_ONE, 'basis' => 'B3 逐行裁定: 停用线路节点 (机 19 已退役), 与在役 44 条同性质 -> 1'];
        }
        if ($isLine && ($isAgent || $isEnterprise)) {
            throw new \DomainException("server {$serverId}: in the 429 line set but also classified as "
                . ($isAgent ? 'agent infrastructure' : 'enterprise exclusive') . ' - refusing to guess');
        }
        if ($isAgent) {
            return ['category' => self::S_AGENT_INFRA, 'shard_id' => null, 'basis' => '修-6/F20 插件节点 52-55, agent 通道交付, 保持 NULL'];
        }
        if ($isEnterprise) {
            $basis = $hitGroups !== []
                ? 'group_ids 含企业组 [' . implode(',', $hitGroups) . '], 保持 NULL'
                : '登记为企业库存节点 (suzu_enterprise_inventory_nodes), 保持 NULL';
            return ['category' => self::S_ENTERPRISE, 'shard_id' => null, 'basis' => $basis];
        }
        if ($isLine) {
            return ['category' => self::S_LINE, 'shard_id' => self::SHARD_ONE, 'basis' => '429 迁移前真实 HTTP 拉取集合成员 -> 1'];
        }
        return ['category' => self::S_UNCLASSIFIED, 'shard_id' => null, 'basis' => '不属 429 拉取集合、非企业、非插件节点: 保持 NULL, 未分类待裁'];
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
