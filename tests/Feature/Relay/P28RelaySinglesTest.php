<?php

namespace Tests\Feature\Relay;

use App\Models\RelayAddressChange;
use App\Models\RelayAuditLog;
use App\Models\RelayConfigOutbox;
use App\Models\ServerMachine;
use App\Services\Relay\MachineOfflineWatchService;
use App\Services\Relay\MachineRoleService;
use App\Services\Relay\RelayConfigService;
use App\Services\Relay\RelayRuleService;
use Illuminate\Support\Str;

/**
 * R2-P3-072 (P-28 singles) relay-side fixes: F-P-28-30/31
 * (offline watch), F-P-28-33/36/37/38 (machine role service).
 * Fictional data only.
 */
class P28RelaySinglesTest extends RelayTestCase
{
    private function bareMachine(string $name, string $role): ServerMachine
    {
        $machine = ServerMachine::create([
            'name' => $name,
            'token' => Str::random(40),
            'is_active' => true,
            'relay_tier' => 'small',
            'role' => $role,
        ]);
        $machine->forceFill(['public_address' => '203.0.113.' . (10 + $machine->id)])->save();
        return $machine->fresh();
    }

    // ---- F-P-28-30/31: never-seen machines age from registration ----

    public function test_never_seen_machine_alerts_after_registration_cutoff(): void
    {
        $machine = $this->enableRelay($this->makeMachine('never-seen'));
        $machine->forceFill(['last_seen_at' => null, 'created_at' => now()->subSeconds(2000)])->save();

        foreach (app(MachineOfflineWatchService::class)->scan() as $row) {
        }
        $alert = RelayAuditLog::where('machine_id', $machine->id)
            ->where('action', 'machine.offline_alert')->first();
        $this->assertNotNull($alert, 'a never-seen machine older than the cutoff must alert');
        $this->assertStringContainsString('last_seen_at=never', (string) $alert->detail);
    }

    public function test_never_seen_machine_within_grace_does_not_alert(): void
    {
        $machine = $this->enableRelay($this->makeMachine('just-registered'));
        $machine->forceFill(['last_seen_at' => null])->save();

        foreach (app(MachineOfflineWatchService::class)->scan() as $row) {
        }
        $this->assertSame(0, RelayAuditLog::where('machine_id', $machine->id)
            ->where('action', 'machine.offline_alert')->count());
    }

    // ---- F-P-28-33: unchanged-address report carries the full shape ----

    public function test_unchanged_address_report_has_all_documented_keys(): void
    {
        $machine = $this->bareMachine('LAND-SAME', ServerMachine::ROLE_LANDING);
        $roles = new MachineRoleService(app(RelayConfigService::class), fn () => true);
        $report = $roles->setPublicAddressWithReport($machine->fresh(), $machine->public_address, 'admin', 1);
        $this->assertSame([], $report['followers']);
        $this->assertArrayHasKey('precheck', $report);
        $this->assertArrayHasKey('address_change_id', $report);
        $this->assertArrayHasKey('address_change_status', $report);
        $this->assertNull($report['precheck']);
        $this->assertNull($report['address_change_id']);
        $this->assertNull($report['address_change_status']);
    }

    // ---- F-P-28-36: public address validation is strict ----

    public function test_public_address_validation_rejects_ip_shaped_garbage_and_bad_labels(): void
    {
        $this->assertFalse(MachineRoleService::isValidPublicAddress('999.999.999.999'));
        $this->assertFalse(MachineRoleService::isValidPublicAddress('singlelabel'));
        $this->assertFalse(MachineRoleService::isValidPublicAddress('-bad.example.com'));
        $this->assertFalse(MachineRoleService::isValidPublicAddress('bad-.example.com'));
        $this->assertFalse(MachineRoleService::isValidPublicAddress(str_repeat('a', 64) . '.example.com'));
        $this->assertTrue(MachineRoleService::isValidPublicAddress('landing-1.example.test'));
        $this->assertTrue(MachineRoleService::isValidPublicAddress('203.0.113.10'));
    }

    // ---- F-P-28-37: deleted landing machine — nothing adopted/published ----

    public function test_resume_with_deleted_landing_machine_supersedes_without_publishing(): void
    {
        $landing = $this->bareMachine('LAND-GONE', ServerMachine::ROLE_LANDING);
        $relay = $this->enableRelay($this->makeMachine('R-ORPHAN'));
        $change = RelayAddressChange::create([
            'machine_id' => $landing->id,
            'address' => '198.51.100.200',
            'actor_type' => 'admin',
            'actor_id' => 1,
            'status' => RelayAddressChange::STATUS_IN_PROGRESS,
            'followers' => [$relay->id => ['status' => 'pending', 'attempts' => 0]],
            'precheck' => null,
        ]);
        $versionBefore = (int) $relay->fresh()->relay_config_version;
        $landing->delete();

        $roles = new MachineRoleService(app(RelayConfigService::class), fn () => true);
        $change = $roles->resumeAddressChange($change->fresh(), 'admin', 1);

        $this->assertSame('superseded', $change->followers[$relay->id]['status']);
        $this->assertSame($versionBefore, (int) $relay->fresh()->relay_config_version,
            'no publish may happen for a deleted landing machine');
    }

    // ---- F-P-28-38: canonical comparison adopts despite encoding drift ----

    public function test_resume_adopts_despite_key_order_and_numeric_string_drift(): void
    {
        $landing = $this->bareMachine('LAND-CANON', ServerMachine::ROLE_LANDING);
        $relay = $this->enableRelay($this->makeMachine('R-CANON'));
        $node = $this->makeNode($landing);
        app(RelayRuleService::class)->create($relay, [
            'name' => 'NODE-CANON', 'transport' => 'tcp', 'listen_ip' => '0.0.0.0',
            'listen_port' => 20501, 'target_type' => 'NODE', 'target_node_id' => $node->id,
        ], 'admin', 1);

        $roles = new MachineRoleService(app(RelayConfigService::class), fn () => true);
        $report = $roles->setPublicAddressWithReport($landing->fresh(), '198.51.100.201', 'admin', 1);
        $change = RelayAddressChange::find($report['address_change_id']);
        $publishedVersion = (int) $change->followers[$relay->id]['version'];

        // Rewrite the published document with drifted encoding: keys
        // reversed at every level and every integer as a string —
        // the same logical document a different encoder would emit.
        $outbox = RelayConfigOutbox::where('machine_id', $relay->id)
            ->where('version', $publishedVersion)->first();
        $doc = json_decode($outbox->payload, true);
        $drift = function ($v) use (&$drift) {
            if (is_array($v)) {
                $out = [];
                foreach (array_reverse(array_keys($v)) as $k) {
                    $out[$k] = $drift($v[$k]);
                }
                return $out;
            }
            return is_int($v) ? (string) $v : $v;
        };
        $outbox->forceFill(['payload' => json_encode($drift($doc))])->save();

        // Rewind the follower to the crash window (pending, unpublished note).
        $followers = $change->followers;
        $followers[$relay->id] = ['status' => 'pending', 'attempts' => 0];
        $change->forceFill([
            'followers' => $followers,
            'status' => RelayAddressChange::STATUS_IN_PROGRESS,
        ])->save();

        $change = $roles->resumeAddressChange($change->fresh(), 'admin', 1);
        $follower = $change->followers[$relay->id];
        $this->assertSame('published', $follower['status']);
        $this->assertSame($publishedVersion, (int) $follower['version'],
            'resume must adopt the logically identical document, not republish');
        $this->assertSame($publishedVersion, (int) $relay->fresh()->relay_config_version);
    }
}
