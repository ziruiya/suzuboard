<?php

namespace Tests\Unit\Shard;

use App\Services\Shard\ShardBackfillClassifier as C;

// DB-06 (R2-P2-C): expectations are frozen literal category/kind values from
// design-final §5.1, NOT the classifier's own constants, so a remapped
// constant value fails here instead of drifting with the implementation.
use PHPUnit\Framework\TestCase;

/**
 * Shard B1: function-level coverage of the backfill classification rules
 * (design-final §5.1 + 修-1, BRIEF-B1 §1.2, main-line ruling #3 for plan NULL).
 */
class ShardBackfillClassifierTest extends TestCase
{
    public function test_user_classification_per_plan(): void
    {
        $expect = [
            1 => ['admin_plan_1', true, 1, 1],
            2 => ['legacy_plan_2', true, 1, 3],
            3 => ['paid_plan_3_5', true, 1, 1],
            4 => ['trial_plan_4', true, 1, 2],
            5 => ['paid_plan_3_5', true, 1, 1],
            6 => ['enterprise_plan_6_7_untouched', false, null, 0],
            7 => ['enterprise_plan_6_7_untouched', false, null, 0],
            8 => ['other_plan_pending', false, null, 0],
            99 => ['other_plan_pending', false, null, 0],
        ];
        foreach ($expect as $plan => [$cat, $assign, $shard, $kind]) {
            $c = C::classifyUser($plan);
            $this->assertSame($cat, $c['category'], "plan {$plan}");
            $this->assertSame($assign, $c['assign'], "plan {$plan}");
            $this->assertSame($shard, $c['shard_id'], "plan {$plan}");
            $this->assertSame($kind, $c['kind'], "plan {$plan}");
        }
    }

    public function test_plan_null_is_never_backfilled(): void
    {
        $c = C::classifyUser(null);
        $this->assertSame('plan_null_pending', $c['category']);
        $this->assertFalse($c['assign']);
        $this->assertNull($c['shard_id']);
    }

    public function test_only_unattributed_rows_are_writable(): void
    {
        $this->assertTrue(C::canWriteUser(null, 0));
        $this->assertFalse(C::canWriteUser(1, 1), 'formal attribution already built');
        $this->assertFalse(C::canWriteUser(2, 1), 'already moved to another shard');
        $this->assertFalse(C::canWriteUser(null, 2), 'kind set without shard is not overwritten');
        $this->assertFalse(C::canWriteUser(1, 0), 'shard set with kind 0 is not overwritten');
    }

    public function test_special_form_enterprise_group_with_non_enterprise_plan(): void
    {
        $ent = [5, 6, 7, 8, 31];
        $this->assertTrue(C::isEnterpriseGroupNonEnterprisePlan(null, 8, $ent));
        $this->assertTrue(C::isEnterpriseGroupNonEnterprisePlan(3, 8, $ent));
        $this->assertFalse(C::isEnterpriseGroupNonEnterprisePlan(6, 8, $ent));
        $this->assertFalse(C::isEnterpriseGroupNonEnterprisePlan(7, 31, $ent));
        $this->assertFalse(C::isEnterpriseGroupNonEnterprisePlan(3, 1, $ent));
        $this->assertFalse(C::isEnterpriseGroupNonEnterprisePlan(3, null, $ent));
        // plan still decides: plan 3 in group 8 is formal, group untouched
        $this->assertSame(1, C::classifyUser(3)['kind']);
    }

    public function test_special_form_empty_group(): void
    {
        $this->assertTrue(C::isGroupEmpty(null));
        $this->assertTrue(C::isGroupEmpty(0));
        $this->assertFalse(C::isGroupEmpty(1));
    }

    public function test_server_classification(): void
    {
        $ent = [6, 7, 8];
        $entNodes = [61];
        $lines = [1, 2, 26];
        $this->assertSame('line_shard_1', C::classifyServer(1, ['3', '2', '1'], $ent, $entNodes, $lines)['category']);
        $this->assertSame(1, C::classifyServer(26, ['2'], $ent, $entNodes, $lines)['shard_id']);
        $this->assertSame('enterprise_exclusive', C::classifyServer(70, ['8'], $ent, $entNodes, $lines)['category']);
        $this->assertSame('enterprise_exclusive', C::classifyServer(61, ['99'], $ent, $entNodes, $lines)['category']);
        $this->assertNull(C::classifyServer(70, ['8'], $ent, $entNodes, $lines)['shard_id']);
        // F-TP-26-27: the foreach below iterates the implementation's own
        // constant, so it would execute zero assertions if the list were
        // emptied and would silently follow any wrong edit of the list.
        // Pin the plugin-node roster against an independent literal
        // expectation first (the four agent/infrastructure server ids).
        $this->assertSame([52, 53, 54, 55], C::AGENT_INFRA_SERVER_IDS, 'agent infra roster must stay exactly the four known plugin nodes');
        $this->assertCount(4, C::AGENT_INFRA_SERVER_IDS);
        foreach (C::AGENT_INFRA_SERVER_IDS as $id) {
            $c = C::classifyServer($id, ['2'], $ent, $entNodes, $lines);
            $this->assertSame('agent_infrastructure', $c['category'], 'plugin nodes are not enterprise (修-6)');
            $this->assertNull($c['shard_id']);
        }
        // B3 per-row final dispositions (chief-review-b1 items 4/5,
        // discharged in B3): 15 is a retired line node -> shard 1;
        // 118 is the BF-STAGING rehearsal node -> excluded by ruling.
        $c15 = C::classifyServer(15, ['2'], $ent, $entNodes, $lines);
        $this->assertSame('line_shard_1', $c15['category']);
        $this->assertSame(1, $c15['shard_id']);
        $c118 = C::classifyServer(118, [], $ent, $entNodes, $lines);
        $this->assertSame('excluded_staging', $c118['category']);
        $this->assertNull($c118['shard_id']);
        $this->assertSame('unclassified_pending', C::classifyServer(119, null, $ent, $entNodes, $lines)['category']);
    }

    public function test_line_set_conflicting_with_enterprise_or_agent_is_refused(): void
    {
        try {
            C::classifyServer(70, ['8'], [8], [], [70]);
            $this->fail('enterprise server in line set must be refused');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(\DomainException::class);
        C::classifyServer(52, ['2'], [8], [], [52]);
    }

    public function test_machine_carries_enterprise(): void
    {
        $cat = [1 => 'line_shard_1', 61 => 'enterprise_exclusive', 62 => 'enterprise_exclusive', 52 => 'agent_infrastructure', 15 => 'unclassified_pending'];
        $this->assertSame(['carries_enterprise' => 1, 'enterprise_server_ids' => [61, 62]], C::classifyMachine([62, 1, 61], $cat));
        $this->assertSame(['carries_enterprise' => 0, 'enterprise_server_ids' => []], C::classifyMachine([1, 52, 15], $cat));
        $this->assertSame(['carries_enterprise' => 0, 'enterprise_server_ids' => []], C::classifyMachine([], $cat));
    }

    public function test_parse_line_ids(): void
    {
        $this->assertSame([1, 2, 26], C::parseLineIds("# 429 pull\n26, 2\n1 2\n"));
        $this->expectException(\InvalidArgumentException::class);
        C::parseLineIds("1,abc");
    }
}
