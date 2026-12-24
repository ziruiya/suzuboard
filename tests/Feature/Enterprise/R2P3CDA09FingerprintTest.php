<?php

namespace Tests\Feature\Enterprise;

use App\Models\EnterpriseInventoryAlert;
use App\Models\EnterpriseInventoryRule;
use App\Models\EnterprisePurpose;
use App\Services\Enterprise\EnterpriseCapacityService;

/**
 * R2-P3-C-DA-09: provider-codename fingerprint scrub (F-D-02-54, F-D-03-21,
 * F-P-12-31, F-P-12-33, F-P-18-26). The codename must not appear in source
 * comments or operator-facing messages of the scrubbed files; the provider
 * VALUE itself stays the EnterprisePurpose::PROVIDER_* DB contract
 * (F-P-12-34 disposition: value retained, see build record).
 */
class R2P3CDA09FingerprintTest extends EnterpriseTestCase
{
    private function base(): string
    {
        return dirname(__DIR__, 3);
    }

    public function test_scrubbed_files_carry_no_codename_literal(): void
    {
        $wholeFiles = [
            'app/Models/EnterpriseInventoryRule.php',
            'app/Models/EnterpriseLegacyEntryRule.php',
            'app/Services/Enterprise/EnterpriseCapacityService.php',
            'database/migrations/2026_11_29_000002_ent_r2_relay_bindings.php',
        ];
        foreach ($wholeFiles as $rel) {
            $this->assertStringNotContainsString('csmzzmb', file_get_contents($this->base() . '/' . $rel), $rel);
        }
        // F-D-02-54 is scoped to the purpose table segment of the inventory
        // migration plus the internal-domain example on the same table.
        $migration = file_get_contents($this->base() . '/database/migrations/2026_11_24_000002_create_suzu_enterprise_inventory.php');
        $start = strpos($migration, 'suzu_enterprise_purpose');
        $end = strpos($migration, 'suzu_enterprise_inventory_config');
        $segment = substr($migration, $start, $end - $start);
        $this->assertStringNotContainsString('csmzzmb', $segment, 'purpose-table segment');
        $this->assertStringNotContainsString('ent.suzu.club', $migration, 'internal domain example');
    }

    public function test_capacity_messages_carry_no_codename_but_provider_contract_intact(): void
    {
        config(['suzu_enterprise.rule_capacity_total' => 10]);
        $capacity = app(EnterpriseCapacityService::class);
        $makeRule = function (int $port) {
            return EnterpriseInventoryRule::create([
                'purpose_id' => $this->purpose->id,
                'provider' => EnterprisePurpose::PROVIDER_CSMZZMB,
                'public_entry_port' => $port,
                'target_ip' => '203.0.113.20',
                'target_port' => 21000,
                'status' => EnterpriseInventoryRule::STATUS_READY,
            ]);
        };
        for ($i = 0; $i < 8; $i++) {
            $makeRule(42000 + $i);
        }
        $snapshot = $capacity->evaluate();
        $this->assertSame(EnterpriseCapacityService::STATE_WARN, $snapshot['state']);
        // Data contract preserved: snapshot still reports the DB provider key.
        $this->assertSame(EnterprisePurpose::PROVIDER_CSMZZMB, $snapshot['provider']);
        $warn = EnterpriseInventoryAlert::where('alert_type', EnterpriseInventoryAlert::TYPE_RULE_CAPACITY_WARN)->first();
        $this->assertNotNull($warn);
        $this->assertStringNotContainsString('csmzzmb', (string) $warn->message, 'warn alert message');

        $makeRule(42008);
        $snapshot = $capacity->evaluate();
        $this->assertSame(EnterpriseCapacityService::STATE_STOP, $snapshot['state']);
        $stop = EnterpriseInventoryAlert::where('alert_type', EnterpriseInventoryAlert::TYPE_RULE_CAPACITY_STOP)->first();
        $this->assertNotNull($stop);
        $this->assertStringNotContainsString('csmzzmb', (string) $stop->message, 'stop alert message');
        try {
            $capacity->assertCanRegister();
            $this->fail('assertCanRegister must throw at stop threshold');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('csmzzmb', $e->getMessage(), 'exception message');
        }
    }
}
