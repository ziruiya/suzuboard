<?php

namespace Tests\Unit\Shard;

use App\Services\Shard\ShardBackfillClassifier as C;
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
            1 => [C::U_ADMIN, true, 1, C::KIND_FORMAL],
            2 => [C::U_LEGACY, true, 1, C::KIND_LEGACY],
            3 => [C::U_PAID, true, 1, C::KIND_FORMAL],
            4 => [C::U_TRIAL, true, 1, C::KIND_TEMPORARY],
            5 => [C::U_PAID, true, 1, C::KIND_FORMAL],
            6 => [C::U_ENTERPRISE, false, null, C::KIND_UNASSIGNED],
            7 => [C::U_ENTERPRISE, false, null, C::KIND_UNASSIGNED],
            8 => [C::U_OTHER_PLAN, false, null, C::KIND_UNASSIGNED],
            99 => [C::U_OTHER_PLAN, false, null, C::KIND_UNASSIGNED],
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
        $this->assertSame(C::U_PLAN_NULL, $c['category']);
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
        $this->assertSame(C::KIND_FORMAL, C::classifyUser(3)['kind']);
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
        $this->assertSame(C::S_LINE, C::classifyServer(1, ['3', '2', '1'], $ent, $entNodes, $lines)['category']);
        $this->assertSame(1, C::classifyServer(26, ['2'], $ent, $entNodes, $lines)['shard_id']);
        $this->assertSame(C::S_ENTERPRISE, C::classifyServer(70, ['8'], $ent, $entNodes, $lines)['category']);
        $this->assertSame(C::S_ENTERPRISE, C::classifyServer(61, ['99'], $ent, $entNodes, $lines)['category']);
        $this->assertNull(C::classifyServer(70, ['8'], $ent, $entNodes, $lines)['shard_id']);
        foreach (C::AGENT_INFRA_SERVER_IDS as $id) {
            $c = C::classifyServer($id, ['2'], $ent, $entNodes, $lines);
            $this->assertSame(C::S_AGENT_INFRA, $c['category'], 'plugin nodes are not enterprise (修-6)');
            $this->assertNull($c['shard_id']);
        }
        // B3 per-row final dispositions (chief-review-b1 items 4/5,
        // discharged in B3): 15 is a retired line node -> shard 1;
        // 118 is the BF-STAGING rehearsal node -> excluded by ruling.
        $c15 = C::classifyServer(15, ['2'], $ent, $entNodes, $lines);
        $this->assertSame(C::S_LINE, $c15['category']);
        $this->assertSame(1, $c15['shard_id']);
        $c118 = C::classifyServer(118, [], $ent, $entNodes, $lines);
        $this->assertSame(C::S_EXCLUDED_STAGING, $c118['category']);
        $this->assertNull($c118['shard_id']);
        $this->assertSame(C::S_UNCLASSIFIED, C::classifyServer(119, null, $ent, $entNodes, $lines)['category']);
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
        $cat = [1 => C::S_LINE, 61 => C::S_ENTERPRISE, 62 => C::S_ENTERPRISE, 52 => C::S_AGENT_INFRA, 15 => C::S_UNCLASSIFIED];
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
