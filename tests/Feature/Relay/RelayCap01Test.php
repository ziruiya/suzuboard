<?php

namespace Tests\Feature\Relay;

use App\Services\Relay\RelayRuleService;
use App\Services\Relay\RelayValidationException;

/**
 * RELAY-CAP-01 (ENT-R4 prerequisite, P1): re-enabling an existing rule
 * on a machine at its rule limit must succeed — the re-enable increment
 * is zero because the row already exists inside the total count. The
 * total-rows capacity model itself is unchanged: creating a new row at
 * the limit still fails, and disabled rows still count toward it.
 *
 * Fixture shape (mirrors an at-limit fault injection): RelayVendorA
 * 41/41 and RelayVendorB 40/40 — a rule stopped for the injection
 * could not be re-enabled through the service layer, and the tier
 * limit had to be raised temporarily instead; GPT ruled that
 * workaround must not become the standing procedure.
 */
class RelayCap01Test extends RelayTestCase
{
    private function rules(): RelayRuleService
    {
        return app(RelayRuleService::class);
    }

    public function test_reenable_at_limit_succeeds_while_create_still_fails(): void
    {
        $machine = $this->enableRelay($this->makeMachine('CAP01'));
        $machine->forceFill(['relay_rules_limit' => 2])->save();
        $machine = $machine->fresh();
        $this->assertSame(2, $machine->relayRulesLimit());

        $a = $this->rules()->create($machine, $this->manualRule(['listen_port' => 20001, 'name' => 'cap-a']));
        $this->rules()->create($machine, $this->manualRule(['listen_port' => 20002, 'name' => 'cap-b']));

        // At the limit: creating a third row is refused.
        try {
            $this->rules()->create($machine, $this->manualRule(['listen_port' => 20003, 'name' => 'cap-c']));
            $this->fail('create at the limit should be rejected');
        } catch (RelayValidationException $e) {
            $this->assertStringContainsString('rule limit reached', $e->getMessage());
        }
        // F-TP-16-13: the refusal must not insert the third row.
        $this->assertSame(2, \App\Models\RelayRule::where('machine_id', $machine->id)->count());

        // Disable one rule; its row still counts toward the total, so
        // creation is STILL refused (total-rows model preserved).
        $this->rules()->setEnabled($a, false);
        $this->assertFalse((bool) $a->fresh()->enabled);
        try {
            $this->rules()->create($machine, $this->manualRule(['listen_port' => 20003, 'name' => 'cap-c']));
            $this->fail('create with a disabled row at the limit should still be rejected');
        } catch (RelayValidationException $e) {
            $this->assertStringContainsString('rule limit reached', $e->getMessage());
        }
        $this->assertSame(2, \App\Models\RelayRule::where('machine_id', $machine->id)->count());

        // The regression: re-enabling the existing row must succeed
        // (increment zero) even though the machine is at its limit.
        $reenabled = $this->rules()->setEnabled($a->fresh(), true);
        $this->assertTrue((bool) $reenabled->enabled);
    }

    public function test_reenable_still_requires_active_relay_machine(): void
    {
        $machine = $this->enableRelay($this->makeMachine('CAP01B'));
        $rule = $this->rules()->create($machine, $this->manualRule(['listen_port' => 20011, 'name' => 'cap-x']));
        $this->rules()->setEnabled($rule, false);

        // The machine's relay was switched off meanwhile: re-enable
        // must still refuse (only the capacity assertion moved).
        $machine->forceFill(['relay_enabled' => false])->save();
        try {
            $this->rules()->setEnabled($rule->fresh(), true);
            $this->fail('re-enable on a non-active relay machine should be rejected');
        } catch (RelayValidationException $e) {
            $this->assertStringContainsString('not an active relay machine', $e->getMessage());
        }
    }
}
