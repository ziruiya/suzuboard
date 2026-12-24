<?php

namespace Tests\Feature\Relay;

use App\Models\RelayConfigOutbox;
use App\Models\RelayRevocation;
use App\Models\RelayRule;
use App\Models\ServerMachine;
use App\Services\Relay\RelayConfigService;
use App\Services\Relay\RelayRuleService;
use RuntimeException;

class RelayConsistencyScenariosTest extends RelayTestCase
{
    private ServerMachine $machine;
    private RelayConfigService $config;
    private RelayRule $rule;
    private array $doc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = app(RelayConfigService::class);
        $this->machine = $this->enableRelay($this->makeMachine('scenario'));
        $this->rule = app(RelayRuleService::class)->create($this->machine, $this->manualRule());
        $this->doc = $this->config->latestForAgent($this->machine);
    }

    private function apply(array $doc): void
    {
        $this->assertTrue($this->config->handleAck($this->machine->fresh(), $doc['version'], $doc['hash'], true));
    }

    private function assertApplied(array $doc): void
    {
        $machine = $this->machine->fresh();
        $this->assertSame($doc['version'], (int) $machine->relay_applied_version);
        $this->assertSame($doc['hash'], $machine->relay_applied_hash);
    }

    public function test_s1_publish_pull_apply(): void
    {
        $this->assertSame($this->rule->rule_code, $this->doc['config']['rules'][0]['rule_code']);
        $this->apply($this->doc);
        $this->assertApplied($this->doc);
        $this->assertSame(RelayRule::STATUS_APPLIED, $this->rule->fresh()->status);
    }

    public function test_s2_hash_mismatch(): void
    {
        // Ground truth before the ack: nothing has ever been applied.
        $this->assertSame(0, (int) $this->machine->fresh()->relay_applied_version);
        $this->assertNull($this->machine->fresh()->relay_applied_hash);
        $this->assertSame(RelayRule::STATUS_APPLYING, $this->rule->fresh()->status);

        $this->assertFalse($this->config->handleAck($this->machine, $this->doc['version'], str_repeat('0', 64), true));

        // Hash mismatch means "change nothing": applied version, applied
        // hash and rule status must be exactly what they were before.
        $after = $this->machine->fresh();
        $this->assertSame(0, (int) $after->relay_applied_version);
        $this->assertNull($after->relay_applied_hash);
        $this->assertSame(RelayRule::STATUS_APPLYING, $this->rule->fresh()->status);
    }

    public function test_s3_unknown_version(): void
    {
        $outboxBefore = RelayConfigOutbox::where('machine_id', $this->machine->id)->count();
        $this->assertFalse($this->config->handleAck($this->machine, $this->doc['version'] + 1, $this->doc['hash'], true));
        // F-TP-16-15: a refused ACK must leave every state surface untouched.
        $machine = $this->machine->fresh();
        $this->assertSame(0, (int) $machine->relay_applied_version);
        $this->assertNull($machine->relay_applied_hash);
        $this->assertSame(RelayRule::STATUS_APPLYING, $this->rule->fresh()->status);
        $this->assertSame($outboxBefore, RelayConfigOutbox::where('machine_id', $this->machine->id)->count());
    }

    private function removeAppliedRule(): RelayRevocation
    {
        $this->apply($this->doc);
        app(RelayRuleService::class)->delete($this->rule->fresh());
        $open = RelayRevocation::openFor($this->machine->id, $this->rule->rule_code);
        $this->assertNotNull($open);
        return $open;
    }

    public function test_s4_excluding_ack_confirms_removal(): void
    {
        $open = $this->removeAppliedRule();
        $excluding = $this->config->latestForAgent($this->machine);
        $this->assertSame([], $excluding['config']['rules']);
        $this->apply($excluding);
        $this->assertNotNull($open->fresh()->confirmed_at);
    }

    public function test_s5_partial_application_and_recovery(): void
    {
        $before = $this->machine->fresh()->relay_applied_version;
        $this->assertTrue($this->config->handleAck($this->machine, $this->doc['version'], $this->doc['hash'], false, 'partial'));
        $this->assertSame('partial', $this->machine->fresh()->relay_last_error);
        $this->assertSame(RelayRule::STATUS_UNKNOWN, $this->rule->fresh()->status);
        $this->assertSame($before, $this->machine->fresh()->relay_applied_version);
        $this->config->publish($this->machine);
        $fixed = $this->config->latestForAgent($this->machine);
        $this->apply($fixed);
        $this->assertApplied($fixed);
        $this->assertNull($this->machine->fresh()->relay_last_error);
        $this->assertSame(RelayRule::STATUS_APPLIED, $this->rule->fresh()->status);
    }

    public function test_s6_failed_persistence_rolls_back_publish(): void
    {
        $before = RelayConfigOutbox::orderBy('id')->pluck('status', 'id')->all();
        $dispatcher = RelayConfigOutbox::getEventDispatcher();
        RelayConfigOutbox::setEventDispatcher(clone $dispatcher);
        try {
            RelayConfigOutbox::created(fn () => throw new RuntimeException('injected failure'));
            $this->config->publish($this->machine);
            $this->fail('Expected outbox failure');
        } catch (RuntimeException $e) {
            $this->assertSame('injected failure', $e->getMessage());
        } finally {
            RelayConfigOutbox::setEventDispatcher($dispatcher);
        }
        $this->assertSame($this->doc['version'], (int) $this->machine->fresh()->relay_config_version);
        $this->assertSame($before, RelayConfigOutbox::orderBy('id')->pluck('status', 'id')->all());
        $this->assertSame($this->doc, $this->config->latestForAgent($this->machine));
    }

    public function test_s7_replay_does_not_regress(): void
    {
        $this->config->publish($this->machine);
        $latest = $this->config->latestForAgent($this->machine);
        $this->assertGreaterThan($this->doc['version'], $latest['version']);
        $this->apply($latest);
        $this->apply($this->doc);
        $this->assertApplied($latest);
    }

    public function test_s8_restart_preserves_applied_state_and_open_obligations(): void
    {
        $open = $this->removeAppliedRule();
        $this->app->forgetInstance(RelayConfigService::class);
        $this->config = app(RelayConfigService::class);
        $this->machine = ServerMachine::findOrFail($this->machine->id);
        $this->assertApplied($this->doc);
        $this->assertSame([], $this->config->latestForAgent($this->machine)['config']['rules']);
        // DB-06: assert the open obligation by its semantic identity
        // (same row, same rule, still unconfirmed), not by a whole-row
        // attribute dump that breaks on any schema/default change.
        $stillOpen = RelayRevocation::where('machine_id', $this->machine->id)
            ->whereNull('confirmed_at')->get();
        $this->assertCount(1, $stillOpen);
        $this->assertSame((int) $open->id, (int) $stillOpen->first()->id);
        $this->assertSame($open->rule_code, $stillOpen->first()->rule_code);
        $this->assertNull($stillOpen->first()->confirmed_at);
    }
}
