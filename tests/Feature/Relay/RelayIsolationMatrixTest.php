<?php

namespace Tests\Feature\Relay;

use App\Models\RelayRule;
use App\Models\RelayRuleStat;
use App\Models\RelayTrafficBatch;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\NodeConfigProjection;
use App\Services\NodeStateSnapshot;
use App\Services\Relay\RelayConfigService;
use App\Services\Relay\RelayRuleService;
use App\Services\ServerService;

class RelayIsolationMatrixTest extends RelayTestCase
{
    private ServerMachine $a;
    private ServerMachine $b;
    private RelayRule $rule;
    private const API = '/api/v2/server/machine/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->enableRelay($this->makeMachine('A'));
        $this->b = $this->enableRelay($this->makeMachine('B'));
        $this->rule = app(RelayRuleService::class)->create($this->a, $this->manualRule());
    }

    private function credentials(ServerMachine $claimed): array
    {
        return ['machine_id' => $claimed->id, 'token' => $this->b->token];
    }

    public function test_foreign_config_is_inaccessible(): void
    {
        foreach ([$this->a, $this->b] as $machine) {
            $response = $this->postJson(self::API . 'relay/config', $this->credentials($machine));
            $response->assertStatus($machine === $this->a ? 403 : 200)->assertDontSee($this->rule->rule_code);
        }
    }

    public function test_foreign_ack_is_rejected(): void
    {
        $doc = app(RelayConfigService::class)->latestForAgent($this->a);
        foreach ([$this->a, $this->b] as $machine) {
            $before = $machine->fresh()->relay_applied_version;
            $this->postJson(self::API . 'relay/ack', $this->credentials($machine) + [
                'version' => $doc['version'], 'hash' => $doc['hash'], 'applied' => true,
            ])->assertStatus($machine === $this->a ? 403 : 422);
            $this->assertSame($before, $machine->fresh()->relay_applied_version);
        }
    }

    public function test_foreign_status_cannot_change_heartbeat(): void
    {
        $before = $this->a->fresh()->last_seen_at;
        $this->postJson(self::API . 'status', $this->credentials($this->a) + [
            'cpu' => 20, 'mem' => ['total' => 100, 'used' => 20],
        ])->assertForbidden();
        $this->assertSame($before, $this->a->fresh()->last_seen_at);
    }

    public function test_foreign_traffic_is_not_booked(): void
    {
        $this->postJson(self::API . 'relay/traffic', $this->credentials($this->b) + [
            'batches' => [[
                'rule_code' => $this->rule->rule_code, 'boot_id' => 'b1', 'seq' => 1,
                'period_start' => 1800000000, 'period_end' => 1800000300,
                'bytes_in' => 500, 'bytes_out' => 700,
            ]],
        ])->assertOk()->assertJsonPath('data.accepted', 0)->assertJsonPath('data.rejected', 1)
            ->assertJsonPath('data.rejected_batches.0.reason', 'unknown_rule');
        $this->assertSame(0, RelayTrafficBatch::count());
        $this->assertSame(0, RelayRuleStat::count());
    }

    public function test_certificate_projection_requires_own_machine(): void
    {
        // F-TP-16-20: synthetic placeholders only — never PEM-shaped or
        // copyable as real certificate material.
        $cert = ['cert_mode' => 'content', 'cert_content' => 'SYNTHETIC-CERT-PLACEHOLDER-NOT-A-CERTIFICATE', 'key_content' => 'SYNTHETIC-KEY-PLACEHOLDER-NOT-A-KEY'];
        $node = $this->makeNode($this->a, ['cert_config' => $cert])->fresh();
        $allows = fn (ServerMachine $machine) => fn (Server $candidate) =>
            $candidate->machine_id === $machine->id && ServerService::isMachineDeliverable($candidate);
        // DB-06: exercise the production entry NodeSyncService::snapshot
        // (the path UniProxyController calls for 'sync.config') rather
        // than NodeStateSnapshot::read in isolation. The $allows predicate
        // is the controller's own shape (own machine + machine-deliverable).
        $this->assertNull(\App\Services\NodeSyncService::snapshot($node->id, 'sync.config', $allows($this->b)));
        $this->assertSame($cert, NodeConfigProjection::project($node)['cert_config']);
        $own = \App\Services\NodeSyncService::snapshot($node->id, 'sync.config', $allows($this->a));
        $this->assertSame($cert, $own['config']['cert_config']);
    }
}
