<?php

namespace Tests\Feature\SuzuEndpoint;

use App\Models\Server;
use App\Models\SuzuEndpointChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

/**
 * Regression tests for F-P-14-01 (Server mass assignment) and
 * F-P-14-16 (SuzuEndpointChange append-only guard).
 */
class ModelGuardP14Test extends TestCase
{
    use RefreshDatabase;

    private function makeChange(array $overrides = []): SuzuEndpointChange
    {
        return SuzuEndpointChange::create(array_merge([
            'contract_id' => 1,
            'action' => SuzuEndpointChange::ACTION_SNAPSHOT,
            'actor_id' => 7,
            'from_revision' => 1,
            'to_revision' => 2,
            'old_binding' => ['current_entry_ip' => '192.0.2.1'],
            'rollback_status' => SuzuEndpointChange::ROLLBACK_NONE,
        ], $overrides));
    }

    public function test_server_create_ignores_credential_and_runtime_fields(): void
    {
        $server = Server::create([
            'name' => 'guard-node',
            'type' => Server::TYPE_VLESS,
            'host' => 'node.example.test',
            'port' => 443,
            'server_port' => 443,
            'rate' => 1,
            'password' => 'injected-password',
            'ss2022_key' => 'injected-ss2022-key',
            'ss2022_key_stage' => 0,
            'node_token_hash' => 'injected-token-hash',
            'node_token_prev_hash' => 'injected-prev-hash',
            'u' => 999999,
            'd' => 888888,
            'last_check_at' => 1234567890,
            'last_push_at' => 1234567890,
        ]);

        $this->assertSame('guard-node', $server->name);
        $this->assertNull($server->getAttribute('password'));
        $this->assertNull($server->getAttribute('ss2022_key'));
        $this->assertNull($server->getAttribute('node_token_hash'));
        $this->assertNull($server->getAttribute('node_token_prev_hash'));
        $this->assertNotSame(999999, (int) $server->getAttribute('u'));
        $this->assertNotSame(1234567890, (int) $server->getAttribute('last_check_at'));
    }

    public function test_server_update_ignores_credential_fields_but_allows_operator_fields(): void
    {
        $server = Server::create([
            'name' => 'before',
            'type' => Server::TYPE_VLESS,
            'host' => 'node.example.test',
            'port' => 443,
            'server_port' => 443,
            'rate' => 1,
        ]);
        $server->forceFill(['ss2022_key' => 'stored-key'])->saveQuietly();

        $server->update([
            'name' => 'after',
            'ss2022_key' => 'injected-key',
            'node_token_hash' => 'injected-hash',
            'password' => 'injected-password',
        ]);

        $server->refresh();
        $this->assertSame('after', $server->name);
        $this->assertSame('stored-key', $server->getAttribute('ss2022_key'));
        $this->assertNull($server->getAttribute('node_token_hash'));
        $this->assertNull($server->getAttribute('password'));
    }

    public function test_server_force_fill_still_writes_credential_fields(): void
    {
        $server = Server::create([
            'name' => 'force-node',
            'type' => Server::TYPE_SHADOWSOCKS,
            'host' => 'node.example.test',
            'port' => 8388,
            'server_port' => 8388,
            'rate' => 1,
        ]);

        $server->forceFill(['ss2022_key' => 'service-written-key', 'ss2022_key_stage' => 3])->saveQuietly();

        $this->assertSame('service-written-key', $server->fresh()->getAttribute('ss2022_key'));
        $this->assertSame(3, (int) $server->fresh()->getAttribute('ss2022_key_stage'));
    }

    public function test_change_audit_fields_cannot_be_rewritten(): void
    {
        $change = $this->makeChange();

        $this->expectException(LogicException::class);
        $change->action = SuzuEndpointChange::ACTION_DNS_CUTOVER;
        $change->save();
    }

    public function test_change_old_binding_cannot_be_rewritten(): void
    {
        $change = $this->makeChange();

        $this->expectException(LogicException::class);
        $change->old_binding = ['current_entry_ip' => '203.0.113.9'];
        $change->save();
    }

    public function test_change_cannot_be_deleted(): void
    {
        $change = $this->makeChange();

        try {
            $change->delete();
            $this->fail('deleting an append-only change row must throw');
        } catch (LogicException) {
            $this->assertSame(1, SuzuEndpointChange::count());
        }
    }

    public function test_change_completion_fields_can_be_filled_in_once(): void
    {
        $change = $this->makeChange();

        // The exact writes SuzuDnsCutoverService performs on success.
        $change->new_binding = ['current_entry_ip' => '192.0.2.2'];
        $change->postcheck_result = ['read_back' => '192.0.2.2', 'verified' => true];
        $change->save();

        $change->rollback_status = SuzuEndpointChange::ROLLBACK_DONE;
        $change->save();

        $fresh = $change->fresh();
        $this->assertSame(SuzuEndpointChange::ROLLBACK_DONE, $fresh->rollback_status);
        $this->assertTrue($fresh->postcheck_result['verified']);
    }

    public function test_change_new_binding_cannot_be_rewritten_after_fill(): void
    {
        $change = $this->makeChange();
        $change->new_binding = ['current_entry_ip' => '192.0.2.2'];
        $change->save();

        $this->expectException(LogicException::class);
        $change->new_binding = ['current_entry_ip' => '192.0.2.3'];
        $change->save();
    }

    public function test_change_postcheck_result_cannot_be_rewritten_after_fill(): void
    {
        $change = $this->makeChange();
        $change->postcheck_result = ['read_back' => '192.0.2.9', 'verified' => false];
        $change->rollback_status = SuzuEndpointChange::ROLLBACK_FAILED;
        $change->save();

        $this->expectException(LogicException::class);
        $change->postcheck_result = ['read_back' => '192.0.2.9', 'verified' => true];
        $change->save();
    }

    public function test_change_rollback_status_rejects_bogus_target_value(): void
    {
        $change = $this->makeChange();

        $this->expectException(LogicException::class);
        $change->rollback_status = 'bogus_value';
        $change->save();
    }

    public function test_change_rollback_status_cannot_transition_twice(): void
    {
        $change = $this->makeChange();
        $change->rollback_status = SuzuEndpointChange::ROLLBACK_FAILED;
        $change->save();

        $this->expectException(LogicException::class);
        $change->rollback_status = SuzuEndpointChange::ROLLBACK_DONE;
        $change->save();
    }
}
