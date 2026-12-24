<?php

namespace Tests\Feature\Enterprise;

use App\Models\EnterpriseInventoryKit;
use App\Models\ServerGroup;

/**
 * F-TP-05-17: fixture group layout must not depend on autoincrement
 * ids starting at 1 (a seed/migration pre-insert would shift them).
 * This test replaces the captured groups with high-id equivalents
 * (101/102/105, as if five groups already existed before the fixture
 * ran), rebinds the VIP setting through the same helper setUp uses,
 * and verifies the kit-building path still works purely from the
 * captured group objects.
 */
class EnterpriseFixtureGroupIdsTest extends EnterpriseTestCase
{
    private function highGroup(int $id, string $name): ServerGroup
    {
        $group = new ServerGroup();
        $group->forceFill(['id' => $id, 'name' => $name])->save();
        return $group;
    }

    public function test_fixture_works_when_group_ids_do_not_start_at_one(): void
    {
        $this->ordinaryGroup = $this->highGroup(101, '普通组-高id');
        $this->vipGroup = $this->highGroup(102, 'VIP组-高id');
        $this->templateGroup = $this->highGroup(105, '企业模板组-高id');
        $this->bindVipGroupSetting();

        $this->assertSame(102, (int) admin_setting('enterprise_vip_group_id'));
        $vipServer = $this->makeVipServer();
        $this->assertSame(['102'], $vipServer->group_ids);

        $kit = $this->buildReadyKit();
        $this->assertSame(EnterpriseInventoryKit::STATUS_READY, $kit->fresh()->status);
    }
}
