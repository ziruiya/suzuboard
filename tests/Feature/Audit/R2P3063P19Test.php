<?php

namespace Tests\Feature\Audit;

use App\Models\EnterpriseEntryBinding as Binding;
use App\Models\EnterpriseInventoryAlert;
use App\Models\EnterpriseInventoryConfig;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryLog;
use App\Models\EnterpriseInventoryNode;
use App\Models\EnterpriseInventoryRule;
use App\Models\EnterpriseKitContractSnapshot;
use App\Models\EnterpriseOrderIntent;
use App\Models\EnterprisePurpose;
use App\Models\EnterpriseRecoveryAttempt;
use App\Models\Server;
use App\Models\User;
use App\Services\Enterprise\EnterpriseAssignmentService;
use App\Services\Enterprise\EnterpriseInventoryHealthService;
use App\Services\Enterprise\EnterpriseInventoryService;
use App\Services\Enterprise\EnterpriseKitBuildException;
use App\Services\Enterprise\EnterpriseKitBuilderService;
use App\Services\Enterprise\EnterpriseKitRecoveryService;
use App\Services\Enterprise\EnterpriseLifecycleService;
use App\Services\Enterprise\EnterpriseRelayDnsService;
use App\Services\Enterprise\EnterpriseRelayKitBuilderService;
use App\Services\Enterprise\KitProbe;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Enterprise\EnterpriseTestCase;

/**
 * R2-P3-063 (P-19 singles, 25 items) regression coverage.
 * Item-by-item; structural assertions are used only where the defect
 * is itself structural (config sourcing, naming format, clarified
 * contracts) and are labelled as such in the test names.
 */
class R2P3063P19Test extends EnterpriseTestCase
{
    private function setKitStatus(EnterpriseInventoryKit $kit, string $status, array $extra = []): void
    {
        EnterpriseInventoryKit::withoutStatusGuard(function () use ($kit, $status, $extra) {
            $kit->forceFill(array_merge(['status' => $status], $extra))->save();
        });
    }

    private function src(string $rel): string
    {
        return file_get_contents(base_path($rel));
    }

    private function rebindProbe(callable $through, ?callable $tcp = null): void
    {
        $fake = new class($through, $tcp) implements KitProbe {
            public function __construct(private $through, private $tcp) {}
            public function tcpReachable(string $host, int $port): bool
            {
                return $this->tcp ? ($this->tcp)($host, $port) : true;
            }
            public function probeThroughNode(EnterpriseInventoryKit $kit, int $serverId, User $probeUser): array
            {
                return ($this->through)($kit, $serverId, $probeUser);
            }
        };
        $this->app->instance(KitProbe::class, $fake);
    }

    // F-P-19-01: probe email is a config value; default reproduces the old literal.
    public function test_01_probe_email_comes_from_config(): void
    {
        $this->assertSame('enterprise-probe@suzu.internal', config('suzu_enterprise.probe_email'));
        config(['suzu_enterprise.probe_email' => 'probe@deploy.example']);
        $user = app(EnterpriseInventoryHealthService::class)->probeUser();
        $this->assertSame('probe@deploy.example', $user->email);
    }

    // F-P-19-03: a real execution error is probe_error/delivery_error, never probe_lock.
    public function test_03_execution_errors_are_not_mislabelled_probe_lock(): void
    {
        $kit = $this->buildReadyKit();
        $this->rebindProbe(fn() => throw new \RuntimeException('db exploded'), fn() => throw new \RuntimeException('db exploded'));
        $health = app(EnterpriseInventoryHealthService::class);
        $result = $health->probeKit($kit->fresh(), 'light');
        $names = collect($result['checks'])->pluck('name')->all();
        $this->assertContains('probe_error', $names);
        $this->assertTrue(EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'health.probe_error')->exists());

        $delivery = $health->verifyDelivery($kit->fresh());
        $dnames = collect($delivery['checks'])->pluck('name')->all();
        $this->assertContains('delivery_error', $dnames);
        $this->assertNotContains('probe_lock', $dnames);
    }

    // F-P-19-04: non-204 tunnel answer fails with a truthful detail.
    public function test_04_tunnel_detail_describes_actual_status(): void
    {
        config(['suzu_enterprise.health_verify_backoff_seconds' => [0, 0, 0, 0]]);
        $kit = $this->buildReadyKit();
        $this->rebindProbe(fn() => ['ok' => true, 'exit_ip' => '203.0.113.10', 'status' => 500, 'error' => null]);
        $result = app(EnterpriseInventoryHealthService::class)->probeKit($kit->fresh(), 'full');
        $check = collect($result['checks'])->firstWhere('name', 'tunnel204_primary');
        $this->assertFalse($check['ok']);
        $this->assertStringContainsString('500', $check['detail']);
        $this->assertStringNotContainsString('generate_204 through tunnel', $check['detail']);
    }

    // F-P-19-05: no exit-IP expectation => explicit FAILED exit check, kit fails full verification.
    public function test_05_missing_exit_expectation_is_a_failed_check_not_an_absent_one(): void
    {
        config(['suzu_enterprise.health_verify_backoff_seconds' => [0, 0, 0, 0]]);
        $kit = $this->buildReadyKit();
        EnterpriseInventoryRule::where('kit_id', $kit->id)->delete();
        $result = app(EnterpriseInventoryHealthService::class)->probeKit($kit->fresh(), 'full');
        $exit = collect($result['checks'])->firstWhere('name', 'exit_ip_primary');
        $this->assertNotNull($exit, 'exit_ip check must be present even without an expectation');
        $this->assertFalse($exit['ok']);
        $this->assertFalse($result['ok']);
    }

    // F-P-19-06: verifyDelivery restores the probe group (verified-restore path present).
    public function test_06_delivery_verification_restores_probe_group(): void
    {
        $kit = $this->buildReadyKit();
        $health = app(EnterpriseInventoryHealthService::class);
        $probe = $health->probeUser();
        $probe->group_id = $this->ordinaryGroup->id;
        $probe->save();
        $health->verifyDelivery($kit->fresh());
        $this->assertSame($this->ordinaryGroup->id, (int) $probe->fresh()->group_id);
        $this->assertStringContainsString('delivery.probe_group_restore_failed', $this->src('app/Services/Enterprise/EnterpriseInventoryHealthService.php'));
    }

    // F-P-19-07 (structural+behavioural): health SW1 path reads the shared config value.
    public function test_07_sw1_health_path_uses_configured_path(): void
    {
        $this->assertSame('/SuzuWebSocket', config('suzu_enterprise.sw1_ws_path'));
        $this->assertStringContainsString("config('suzu_enterprise.sw1_ws_path'", $this->src('app/Services/Enterprise/EnterpriseInventoryHealthService.php'));
        $this->assertStringContainsString("config('suzu_enterprise.sw1_ws_path'", $this->src('app/Services/Enterprise/EnterpriseKitBuilderService.php'));
    }

    // F-P-19-08: same-state transition is an explicit logged noop, not a silent return.
    public function test_08_same_state_transition_logs_noop(): void
    {
        $kit = $this->buildReadyKit();
        $before = EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'kit.ready')->count();
        app(EnterpriseInventoryService::class)->transitionInLock($kit->fresh(), EnterpriseInventoryKit::STATUS_READY, 'kit.ready', 'again');
        $this->assertTrue(EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'kit.transition_noop')->exists());
        $this->assertSame($before, EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'kit.ready')->count());
    }

    // F-P-19-09: refreshLevel on a purpose without a config row logs the missing persistence.
    public function test_09_refresh_level_without_config_row_is_logged(): void
    {
        EnterpriseInventoryConfig::where('purpose_id', $this->purpose->id)->delete();
        $ready = app(EnterpriseInventoryService::class)->refreshLevel($this->purpose->id);
        $this->assertSame(0, $ready);
        $this->assertTrue(EnterpriseInventoryLog::where('event', 'inventory.level_config_missing')->exists());
    }

    // F-P-19-10: nextSequence advances past existing kits (lock anchors are structural).
    public function test_10_next_sequence_advances_and_locks_real_rows(): void
    {
        $inv = app(EnterpriseInventoryService::class);
        $this->assertSame(1, $inv->nextSequence($this->purpose->id));
        $kit = $this->buildReadyKit();
        $this->assertSame((int) $kit->sequence + 1, $inv->nextSequence($this->purpose->id));
        $src = $this->src('app/Services/Enterprise/EnterpriseInventoryService.php');
        $this->assertStringContainsString("->select('id')", $src);
        $this->assertStringNotContainsString("->lockForUpdate()\n                ->max('sequence')", $src);
    }

    // F-P-19-12: rebuild with a missing node row fails with a business exception, not an Error.
    public function test_12_rebuild_with_missing_node_row_throws_business_exception(): void
    {
        $kit = $this->buildReadyKit();
        EnterpriseInventoryNode::where('kit_id', $kit->id)->where('node_role', EnterpriseInventoryNode::ROLE_BACKUP)->delete();
        $this->setKitStatus($kit, EnterpriseInventoryKit::STATUS_QUARANTINED);
        $this->registerRulePair();
        try {
            app(EnterpriseKitBuilderService::class)->rebuildKit($kit->fresh());
            $this->fail('rebuild should have thrown');
        } catch (EnterpriseKitBuildException $e) {
            $this->assertStringContainsString('missing its', $e->getMessage());
        }
    }

    // F-P-19-13: rebuild captures contract v2 and advances current_contract_version.
    public function test_13_rebuild_bumps_contract_version(): void
    {
        $kit = $this->buildReadyKit();
        $this->assertSame(1, (int) $kit->fresh()->current_contract_version);
        $this->setKitStatus($kit, EnterpriseInventoryKit::STATUS_QUARANTINED);
        $this->registerRulePair();
        $rebuilt = app(EnterpriseKitBuilderService::class)->rebuildKit($kit->fresh());
        $this->assertSame(2, (int) $rebuilt->fresh()->current_contract_version);
        $this->assertSame(2, (int) EnterpriseKitContractSnapshot::where('kit_id', $kit->id)->max('contract_version'));
    }

    // F-P-19-14: a deferred health result stops build verification without burning retries.
    public function test_14_builder_verify_stops_on_deferred(): void
    {
        config(['suzu_enterprise.build_verify_backoff_seconds' => [1, 1, 1]]);
        $kit = $this->buildReadyKit();
        $stub = new class extends EnterpriseInventoryHealthService {
            public function __construct() {}
            public function verifyKit(EnterpriseInventoryKit $kit, string $mode = 'full', bool $manageTransitions = true): array
            {
                return ['ok' => false, 'deferred' => true, 'checks' => []];
            }
        };
        $this->app->instance(EnterpriseInventoryHealthService::class, $stub);
        app(EnterpriseKitBuilderService::class)->verifyKit($kit->fresh());
        $this->assertTrue(EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'kit.verify.deferred')->exists());
        $this->assertFalse(EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'kit.verify.failed')->exists());
    }

    // F-P-19-15: exhausted build verification writes the terminal log + alert.
    public function test_15_builder_verify_exhaustion_leaves_terminal_record(): void
    {
        config(['suzu_enterprise.build_verify_backoff_seconds' => [0, 0]]);
        $kit = $this->buildReadyKit();
        $this->setKitStatus($kit, EnterpriseInventoryKit::STATUS_VERIFYING);
        $stub = new class extends EnterpriseInventoryHealthService {
            public function __construct() {}
            public function verifyKit(EnterpriseInventoryKit $kit, string $mode = 'full', bool $manageTransitions = true): array
            {
                return ['ok' => false, 'checks' => [['name' => 'x', 'ok' => false, 'detail' => 'no']]];
            }
        };
        $this->app->instance(EnterpriseInventoryHealthService::class, $stub);
        app(EnterpriseKitBuilderService::class)->verifyKit($kit->fresh());
        $this->assertTrue(EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'kit.verify.failed')->exists());
        $this->assertTrue(EnterpriseInventoryAlert::where('kit_id', $kit->id)->where('alert_type', EnterpriseInventoryAlert::TYPE_KIT_VERIFY_FAILED)->exists());
    }

    // F-P-19-16/-17: reality + SW1 settings honour the configured fingerprints.
    public function test_16_17_builder_settings_use_configured_fingerprints(): void
    {
        config([
            'suzu_enterprise.reality_server_name' => 'cam.example.org',
            'suzu_enterprise.reality_utls_fingerprint' => 'firefox',
            'suzu_enterprise.sw1_ws_path' => '/ws-custom',
        ]);
        $builder = app(EnterpriseKitBuilderService::class);
        $kit = $this->buildReadyKit();
        $rule = EnterpriseInventoryRule::where('kit_id', $kit->id)->first();
        $server = $builder->createNodeServer($this->purpose, $kit->fresh(), $rule, EnterpriseInventoryNode::ROLE_PRIMARY, 'ent-x.example.com');
        $this->assertSame('cam.example.org', $server->protocol_settings['reality_settings']['server_name']);
        $this->assertSame('firefox', $server->protocol_settings['utls']['fingerprint']);

        $this->purpose->protocol = EnterprisePurpose::PROTOCOL_SW1;
        $this->purpose->save();
        $swServer = $builder->createNodeServer($this->purpose->fresh(), $kit->fresh(), $rule, EnterpriseInventoryNode::ROLE_PRIMARY, 'ent-y.example.com');
        $this->assertSame('/ws-custom', $swServer->protocol_settings['network_settings']['path']);
    }

    // F-P-19-18 (clarified contract): builder snapshots keep '' as the explicit UNBOUND sentinel.
    public function test_18_snapshot_uuid_sentinel_is_documented(): void
    {
        $kit = $this->buildReadyKit();
        $snapshot = EnterpriseKitContractSnapshot::where('kit_id', $kit->id)->first();
        $this->assertSame('', $snapshot->uuid);
        $this->assertStringContainsString('UNBOUND', $this->src('app/Services/Enterprise/EnterpriseKitBuilderService.php'));
    }

    // F-P-19-20: DEFERRED attempts are invisible to the recovery pass streak.
    public function test_20_deferred_attempts_do_not_break_pass_streak(): void
    {
        $kit = $this->buildReadyKit();
        $episode = 'ep-test-063';
        foreach ([EnterpriseRecoveryAttempt::OUTCOME_PASS, EnterpriseRecoveryAttempt::OUTCOME_PASS, EnterpriseRecoveryAttempt::OUTCOME_DEFERRED] as $i => $outcome) {
            EnterpriseRecoveryAttempt::create([
                'kit_id' => $kit->id, 'episode_id' => $episode, 'round_no' => $i + 1,
                'outcome' => $outcome, 'started_at' => now(), 'finished_at' => now(),
            ]);
        }
        $svc = app(EnterpriseKitRecoveryService::class);
        $m = new \ReflectionMethod($svc, 'consecutivePassStreak');
        $m->setAccessible(true);
        $this->assertSame(2, $m->invoke($svc, (int) $kit->id, $episode));
        $this->assertStringContainsString('OUTCOME_DEFERRED', $this->src('app/Services/Enterprise/EnterpriseKitRecoveryService.php'));
    }

    // F-P-19-21: releaseHold reports whether it actually released; lifecycle counts match.
    public function test_21_release_hold_reports_actual_release(): void
    {
        $assignment = app(EnterpriseAssignmentService::class);
        $intent = EnterpriseOrderIntent::create([
            'user_id' => $this->makeUser()->id, 'purpose_id' => $this->purpose->id,
            'status' => EnterpriseOrderIntent::STATUS_FAILED,
        ]);
        $this->assertFalse($assignment->releaseHold($intent, 'too late'));

        $held = EnterpriseOrderIntent::create([
            'user_id' => $this->makeUser()->id, 'purpose_id' => $this->purpose->id,
            'status' => EnterpriseOrderIntent::STATUS_HELD,
            'hold_expires_at' => now()->subHour(),
        ]);
        $count = app(EnterpriseLifecycleService::class)->releaseExpiredHolds();
        $this->assertSame(1, $count);
        $this->assertSame(EnterpriseOrderIntent::STATUS_FAILED, $held->fresh()->status);
        $this->assertTrue($assignment->releaseHold($held->fresh(), 'again') === false);
    }


    // F-P-19-21 (discriminating): when releaseHold reports no release, the lifecycle counter must not move.
    public function test_21b_lifecycle_counter_follows_release_hold_result(): void
    {
        EnterpriseOrderIntent::create([
            'user_id' => $this->makeUser()->id, 'purpose_id' => $this->purpose->id,
            'status' => EnterpriseOrderIntent::STATUS_HELD,
            'hold_expires_at' => now()->subHour(),
        ]);
        $noRelease = new class extends EnterpriseAssignmentService {
            public function __construct() {}
            public function releaseHold(EnterpriseOrderIntent $intent, string $reason): bool
            {
                return false;
            }
        };
        $lifecycle = new EnterpriseLifecycleService(
            app(EnterpriseInventoryService::class),
            app(\App\Services\Enterprise\EnterpriseGroupMembershipService::class),
            $noRelease,
        );
        $this->assertSame(0, $lifecycle->releaseExpiredHolds());
    }

    // F-P-19-22/-24: lifecycle counters match the kits actually migrated/quarantined.
    public function test_22_24_lifecycle_counts_match_actual_migrations(): void
    {
        $user = $this->makeUser(['expired_at' => time() - 86400]);
        $kit = $this->buildReadyKit();
        $this->setKitStatus($kit, EnterpriseInventoryKit::STATUS_ASSIGNED, ['current_user_id' => $user->id]);
        $lifecycle = app(EnterpriseLifecycleService::class);
        $this->assertSame(1, $lifecycle->expireAssignedKits());
        $this->assertSame(EnterpriseInventoryKit::STATUS_GRACE_HELD, $kit->fresh()->status);
        // Second run: nothing left in ASSIGNED for this user.
        $this->assertSame(0, $lifecycle->expireAssignedKits());

        $kit->forceFill(['grace_until' => now()->subHour()])->save();
        $this->assertSame(1, $lifecycle->quarantineStaleGraceKits());
        $this->assertSame(EnterpriseInventoryKit::STATUS_QUARANTINED, $kit->fresh()->status);
        $this->assertSame(0, $lifecycle->quarantineStaleGraceKits());
    }

    // F-P-19-26: findRecords walks all Cloudflare pages; findRecord refuses a multi-page ambiguity.
    public function test_26_dns_find_records_paginates(): void
    {
        Http::fake(function ($request) {
            $page = (int) ($request->data()['page'] ?? 1);
            $records = $page === 1
                ? [['id' => 'r1', 'name' => 'a.example.com', 'type' => 'A', 'content' => '192.0.2.1']]
                : [['id' => 'r2', 'name' => 'a.example.com', 'type' => 'A', 'content' => '192.0.2.2']];
            return Http::response(['result' => $records, 'result_info' => ['total_pages' => 2]], 200);
        });
        $dns = new EnterpriseRelayDnsService('token-x', 'example.com');
        $all = $dns->findRecords('a.example.com', 'A');
        $this->assertCount(2, $all);
        $this->expectException(\RuntimeException::class);
        $dns->findRecord('a.example.com', 'A');
    }

    // F-P-19-28 (clarified, structural): rule_slot is not the pair discriminator; node_role is.
    public function test_28_rule_slot_clarification_present(): void
    {
        $src = $this->src('app/Services/Enterprise/EnterpriseRelayKitBuilderService.php');
        $this->assertStringContainsString('rule_slot is NOT the pair', $src);
    }

    // F-P-19-29: landing port window defaults reproduce 8501.. and honour config.
    public function test_29_landing_pair_window_defaults_and_config(): void
    {
        $this->assertSame(8500, config('suzu_enterprise.relay_landing_port_base'));
        $this->assertSame(10000, config('suzu_enterprise.relay_landing_port_max'));
        $svc = app(EnterpriseRelayKitBuilderService::class);
        $m = new \ReflectionMethod($svc, 'nextLandingPair');
        $m->setAccessible(true);
        $this->assertSame(8501, $m->invoke($svc, (int) $this->machine->id));
    }

    // F-P-19-30 (structural): relay group name uses the padded #%03d format like the legacy builder.
    public function test_30_relay_group_name_is_zero_padded(): void
    {
        $src = $this->src('app/Services/Enterprise/EnterpriseRelayKitBuilderService.php');
        $this->assertStringContainsString("[STOCK] ENT-%s-#%03d", $src);
        $this->assertStringNotContainsString("[STOCK] ENT-%s-#%d'", $src);
    }

    // F-P-19-31: an \Error out of verifyKit is logged as kit.advance_error, not leaked bare.
    public function test_31_advance_kit_logs_errors_from_verify(): void
    {
        $kit = $this->buildReadyKit();
        $this->setKitStatus($kit, EnterpriseInventoryKit::STATUS_VERIFYING);
        foreach ($kit->nodes as $node) {
            $ruleId = EnterpriseInventoryRule::where('kit_id', $kit->id)->where('node_role', $node->node_role)->value('id');
            Binding::create([
                'kit_id' => $kit->id, 'node_role' => $node->node_role,
                'inventory_node_id' => $node->id, 'inventory_rule_id' => $ruleId,
                'server_id' => $node->server_id, 'relay_machine_id' => $this->machine->id,
                'ingress_port' => 40000 + (int) $node->id, 'dns_alias' => $node->dns_alias, 'legacy_dns_alias' => $node->dns_alias,
                'status' => Binding::STATUS_COMPLETE,
            ]);
        }
        $stubBuilder = new class extends EnterpriseKitBuilderService {
            public function __construct() {}
            public function verifyKit(EnterpriseInventoryKit $kit): void
            {
                throw new \Error('simulated engine error');
            }
        };
        $relay = new EnterpriseRelayKitBuilderService(
            app(\App\Services\Enterprise\EnterpriseRelayTemplateResolver::class),
            app(EnterpriseInventoryService::class),
            $stubBuilder,
            app(\App\Services\Enterprise\EnterpriseRelayMigrationService::class),
            app(\App\Services\Relay\RelayRuleService::class),
            app(EnterpriseRelayDnsService::class),
        );
        $relay->advanceKit($kit->fresh());
        $this->assertTrue(EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'kit.advance_error')->exists());
    }

    // F-P-19-01/-16/-29 config defaults (structural): the config keys exist with historical defaults.
    public function test_config_defaults_reproduce_historical_literals(): void
    {
        $this->assertSame('/SuzuWebSocket', config('suzu_enterprise.sw1_ws_path'));
        $this->assertSame('www.icloud.com', config('suzu_enterprise.reality_server_name'));
        $this->assertSame('chrome', config('suzu_enterprise.reality_utls_fingerprint'));
    }
}
