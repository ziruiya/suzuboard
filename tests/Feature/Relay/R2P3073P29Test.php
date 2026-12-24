<?php

namespace Tests\Feature\Relay;

use App\Models\RelayAddressChange;
use App\Models\RelayConfigOutbox;
use App\Models\RelayRule;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Relay\MachineRoleService;
use App\Services\Relay\RelayConfigService;
use App\Services\Relay\RelayMachineService;
use App\Services\Relay\RelayPorts;
use App\Services\Relay\RelayReconcileService;
use App\Services\Relay\RelayRuleService;
use App\Services\Relay\RelayTargetProbe;
use App\Services\Relay\RelayTrafficService;
use App\Services\Relay\RelayValidationException;
use App\Services\ServerKeyResolver;

/**
 * R2-P3-073 (P-29 singles): regression coverage for the Relay /
 * ServerKeyResolver findings F-P-29-02..11, 13..19, 21, 23, 24.
 * F-P-29-23 has no behavioural test: it is registered as a contract
 * conflict in the build note (the stored-key slicing is a pinned,
 * deployed contract), no code change was made for it.
 */
class R2P3073P29Test extends RelayTestCase
{
    public function test_publish_with_unencodable_document_fails_loudly_and_writes_no_outbox(): void
    {
        $machine = $this->enableRelay($this->makeMachine('M1'));
        $rule = app(RelayRuleService::class)->create($machine->fresh(), $this->manualRule(['listen_port' => 20301]));
        $before = RelayConfigOutbox::where('machine_id', $machine->id)->count();
        $rule->forceFill(['name' => "\xB1\x31 invalid utf8"])->save();

        try {
            app(RelayConfigService::class)->publish($machine->fresh());
            $this->fail('publish must throw on an unencodable document (F-P-29-02)');
        } catch (\JsonException $e) {
            $this->assertSame($before, RelayConfigOutbox::where('machine_id', $machine->id)->count());
        }
    }

    public function test_rollback_rechecks_machine_state_inside_the_transaction(): void
    {
        $landing = $this->makeMachine('L1');
        $node = $this->makeNode($landing);
        $machine = $this->enableRelay($this->makeMachine('M1'));
        app(RelayRuleService::class)->create($machine->fresh(), [
            'name' => 'node rule', 'transport' => 'tcp', 'listen_ip' => '0.0.0.0',
            'listen_port' => 20302, 'target_type' => 'NODE', 'target_node_id' => $node->id,
        ]);
        $version = (int) $machine->fresh()->relay_config_version;
        $this->assertGreaterThan(0, $version);

        // The prober disables the machine mid-validation; the rollback
        // transaction must notice the state change and refuse.
        $disablingProber = function () use ($machine) {
            ServerMachine::whereKey($machine->id)->update([
                'relay_enabled' => false, 'relay_status' => ServerMachine::RELAY_STATUS_DISABLED,
            ]);
            return true;
        };
        $config = new RelayConfigService($disablingProber);
        try {
            $config->rollback($machine->fresh(), $version);
            $this->fail('rollback must refuse when the machine was disabled during validation (F-P-29-03)');
        } catch (RelayValidationException $e) {
            $this->assertStringContainsString('state changed', $e->getMessage());
            $this->assertSame($version, (int) $machine->fresh()->relay_config_version);
        }
    }

    public function test_begin_drain_requires_enabled_and_is_idempotent_without_refreshing_timestamp(): void
    {
        $machines = app(RelayMachineService::class);
        $machine = $this->enableRelay($this->makeMachine('M1'));
        $machine = $machines->beginDrain($machine->fresh());
        $this->assertSame(ServerMachine::RELAY_STATUS_DRAINING, $machine->relay_status);

        $past = now()->subSeconds(600);
        $machine->forceFill(['relay_status_changed_at' => $past])->save();
        $again = $machines->beginDrain($machine->fresh());
        $this->assertSame(
            $past->timestamp,
            (int) $again->relay_status_changed_at,
            'repeat beginDrain must not postpone the drain timeout (F-P-29-05)'
        );

        $disabled = $this->makeMachine('M2');
        $disabled->forceFill(['relay_status' => ServerMachine::RELAY_STATUS_DISABLED])->save();
        $this->expectException(RelayValidationException::class);
        $machines->beginDrain($disabled->fresh());
    }

    public function test_finish_disable_requires_draining(): void
    {
        $machine = $this->enableRelay($this->makeMachine('M1'));
        $this->expectException(RelayValidationException::class);
        app(RelayMachineService::class)->finishDisable($machine->fresh(), 'not draining');
    }

    public function test_set_tier_rejects_negative_limits_but_allows_null(): void
    {
        $machine = $this->makeMachine('M1');
        $ok = app(RelayMachineService::class)->setTier($machine->fresh(), 'small', null, null, null);
        $this->assertSame('small', $ok->relay_tier);
        $this->expectException(RelayValidationException::class);
        app(RelayMachineService::class)->setTier($machine->fresh(), 'small', -1, null, null);
    }

    public function test_port_pool_bounds_come_from_config_with_preflight_defaults(): void
    {
        $this->assertTrue(RelayPorts::inPool(20000));
        $this->assertTrue(RelayPorts::inPool(28999));
        $this->assertFalse(RelayPorts::inPool(29000));
        config(['relay.port_pool_min' => 21000, 'relay.port_pool_max' => 21999]);
        $this->assertFalse(RelayPorts::inPool(20001));
        $this->assertTrue(RelayPorts::inPool(21500));
        $this->assertFalse(RelayPorts::inPool(22000));
    }

    public function test_reconcile_isolates_a_failing_machine_and_still_drains_the_next(): void
    {
        $bad = $this->enableRelay($this->makeMachine('BAD'));
        $good = $this->enableRelay($this->makeMachine('GOOD'));
        foreach ([$bad, $good] as $m) {
            // DRAINING with the empty config already ACKed.
            $m->forceFill([
                'relay_status' => ServerMachine::RELAY_STATUS_DRAINING,
                'relay_status_changed_at' => now(),
                'relay_applied_version' => (int) $m->relay_config_version,
            ])->save();
        }
        $machines = new class(app(RelayConfigService::class)) extends RelayMachineService {
            public function finishDisable(ServerMachine $machine, string $reason, string $actorType = 'system', ?int $actorId = null): ServerMachine
            {
                if ($machine->name === 'BAD') {
                    throw new \RuntimeException('boom on BAD');
                }
                return parent::finishDisable($machine, $reason, $actorType, $actorId);
            }
        };
        $summary = (new RelayReconcileService(app(RelayConfigService::class), $machines))->run();
        $this->assertSame(1, $summary['failed']);
        $this->assertSame(1, $summary['drained']);
        $this->assertSame(ServerMachine::RELAY_STATUS_DISABLED, $good->fresh()->relay_status);
        $this->assertSame(ServerMachine::RELAY_STATUS_DRAINING, $bad->fresh()->relay_status);
    }

    public function test_reconcile_republishes_on_rule_content_drift_not_only_code_set_drift(): void
    {
        $machine = $this->enableRelay($this->makeMachine('M1'));
        $rule = app(RelayRuleService::class)->create($machine->fresh(), $this->manualRule(['listen_port' => 20303]));
        $versionBefore = (int) $machine->fresh()->relay_config_version;
        // Out-of-band content change: same rule_code set, different target port.
        $rule->forceFill(['target_port' => 9999])->save();

        $summary = app(RelayReconcileService::class)->run();
        $this->assertGreaterThanOrEqual(1, $summary['republished'], 'content drift must republish (F-P-29-10)');
        $this->assertGreaterThan($versionBefore, (int) $machine->fresh()->relay_config_version);
    }

    public function test_reconcile_isolates_a_failing_address_change(): void
    {
        $landing = $this->makeMachine('L1');
        $mk = fn (string $addr) => RelayAddressChange::create([
            'machine_id' => $landing->id, 'address' => $addr, 'actor_type' => 'admin', 'actor_id' => 1,
            'status' => RelayAddressChange::STATUS_IN_PROGRESS, 'followers' => [], 'precheck' => null,
        ]);
        $badChange = $mk('198.51.100.201');
        $goodChange = $mk('198.51.100.202');
        $roles = new class(app(RelayConfigService::class)) extends MachineRoleService {
            public static ?int $failOnId = null;
            public function resumeAddressChange(RelayAddressChange $change, string $actorType = 'system', ?int $actorId = null): RelayAddressChange
            {
                if ($change->id === self::$failOnId) {
                    throw new \RuntimeException('boom on change');
                }
                $change->forceFill(['status' => RelayAddressChange::STATUS_COMPLETE]);
                return $change;
            }
        };
        $roles::$failOnId = $badChange->id;
        app()->instance(MachineRoleService::class, $roles);

        $summary = app(RelayReconcileService::class)->run();
        $this->assertSame(1, $summary['address_changes_failed']);
        $this->assertSame(1, $summary['address_changes_resumed']);
        $this->assertSame(1, $summary['address_changes_completed']);
    }

    public function test_create_rejects_negative_rate_and_burst(): void
    {
        $machine = $this->enableRelay($this->makeMachine('M1'));
        foreach (['rate_in_bps', 'rate_out_bps', 'burst_bytes'] as $field) {
            try {
                app(RelayRuleService::class)->create($machine->fresh(), $this->manualRule([
                    'listen_port' => 20304, $field => -5,
                ]));
                $this->fail($field . ' negative must be rejected (F-P-29-14)');
            } catch (RelayValidationException $e) {
                $this->assertStringContainsString($field, $e->getMessage());
            }
        }
    }

    public function test_loop_walk_considers_every_rule_on_a_port_not_only_the_last(): void
    {
        $machine = $this->enableRelay($this->makeMachine('M1'));
        $home = (string) $machine->fresh()->public_address;
        $rules = app(RelayRuleService::class);
        // Created FIRST: the looping edge (target = this machine, port 20200).
        $rules->create($machine->fresh(), $this->manualRule([
            'name' => 'loop edge', 'listen_port' => 20100, 'transport' => 'tcp',
            'target_host' => $home, 'target_port' => 20200,
        ]));
        // Created SECOND, same listen port, harmless edge — a port-keyed
        // map would keep only this one and miss the loop above.
        $rules->create($machine->fresh(), $this->manualRule([
            'name' => 'harmless edge', 'listen_port' => 20100, 'transport' => 'udp',
            'target_host' => '203.0.113.10', 'target_port' => 8443,
        ]));
        $this->expectException(RelayValidationException::class);
        $rules->create($machine->fresh(), $this->manualRule([
            'name' => 'candidate', 'listen_port' => 20200, 'transport' => 'tcp',
            'target_host' => $home, 'target_port' => 20100,
        ]));
    }

    public function test_probe_endpoints_honours_total_budget_and_fails_closed(): void
    {
        $probed = 0;
        $prober = function () use (&$probed) {
            $probed++;
            usleep(50000);
            return true;
        };
        $endpoints = [];
        for ($i = 0; $i < 10; $i++) {
            $endpoints[] = ['host' => '203.0.113.10', 'port' => 8000 + $i, 'label' => 'e' . $i];
        }
        $failed = RelayTargetProbe::probeEndpoints($prober, $endpoints, 2.0, 0.12);
        $this->assertNotEmpty($failed, 'budget exhaustion must fail remaining endpoints closed (F-P-29-19)');
        $this->assertLessThan(10, $probed);
    }

    public function test_ingest_rejects_unencodable_batch_individually_and_caps_batch_count(): void
    {
        $machine = $this->enableRelay($this->makeMachine('M1'));
        $rule = app(RelayRuleService::class)->create($machine->fresh(), $this->manualRule(['listen_port' => 20305]));
        $svc = app(RelayTrafficService::class);
        $batch = fn (int $seq, array $extra = []) => array_merge([
            'rule_code' => $rule->rule_code, 'boot_id' => 'boot-x', 'seq' => $seq,
            'period_start' => now()->timestamp - 60, 'period_end' => now()->timestamp,
            'bytes_in' => 10, 'bytes_out' => 0,
        ], $extra);

        $result = $svc->ingest($machine->fresh(), [
            $batch(1),
            $batch(2, ['note' => "\xB1\x31"]),
            $batch(3),
        ]);
        $this->assertSame(2, $result['accepted']);
        $this->assertSame(1, $result['rejected']);
        $this->assertSame('unencodable_batch', $result['rejected_batches'][0]['reason']);

        $many = [];
        for ($i = 0; $i < RelayTrafficService::MAX_BATCHES_PER_INGEST + 5; $i++) {
            $many[] = ['rule_code' => 'X', 'boot_id' => '', 'seq' => -1, 'period_start' => 0, 'period_end' => 0];
        }
        $capped = $svc->ingest($machine->fresh(), $many);
        $this->assertSame(RelayTrafficService::MAX_BATCHES_PER_INGEST + 5, $capped['rejected']);
        $this->assertSame('batch_limit_exceeded', $capped['rejected_batches'][RelayTrafficService::MAX_BATCHES_PER_INGEST]['reason']);
    }

    public function test_reenable_persists_normalized_snapshot_and_contract_hash(): void
    {
        $landing = $this->makeMachine('L1');
        $node = $this->makeNode($landing);
        $machine = $this->enableRelay($this->makeMachine('M1'));
        $rules = app(RelayRuleService::class);
        $rule = $rules->create($machine->fresh(), [
            'name' => 'node rule', 'transport' => 'tcp', 'listen_ip' => '0.0.0.0',
            'listen_port' => 20306, 'target_type' => 'NODE', 'target_node_id' => $node->id,
        ]);
        $rules->setEnabled($rule->fresh(), false);
        $rule->fresh()->forceFill(['target_snapshot_host' => 'stale.example', 'target_contract_hash' => 'stale'])->save();
        $back = $rules->setEnabled($rule->fresh(), true);
        $this->assertNotSame('stale.example', $back->target_snapshot_host);
        $this->assertSame(RelayRuleService::nodeContractHash($node->fresh()), $back->target_contract_hash);
    }

    public function test_ensure_stored_key_never_overwrites_even_from_a_stale_model(): void
    {
        $node = Server::create([
            'name' => 'ss-node', 'type' => Server::TYPE_SHADOWSOCKS, 'host' => '127.0.0.1',
            'port' => 443, 'server_port' => 443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
            'protocol_settings' => ['cipher' => '2022-blake3-aes-256-gcm'],
        ]);
        $node->forceFill(['ss2022_key' => null])->saveQuietly();
        $stale = Server::find($node->id);
        $fresh = Server::find($node->id);

        $this->assertTrue(ServerKeyResolver::ensureStoredKey($fresh));
        $landed = $fresh->refresh()->ss2022_key;
        $this->assertNotEmpty($landed);
        // The stale instance still believes the key is empty; its write
        // must lose the race instead of overwriting (F-P-29-24).
        $this->assertFalse(ServerKeyResolver::ensureStoredKey($stale));
        $this->assertSame($landed, $node->refresh()->ss2022_key);
    }
}
