<?php

namespace Tests\Feature\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * R2-P3-005 / D-02 compensation drills (isolated sqlite :memory: only,
 * via RefreshDatabase - never a real database).
 *
 * The three 2026_12_23_00020x migrations are the forward fixes for the
 * D-02 P3 findings whose live schema can still be corrected; every
 * other finding in the batch is sealed inside an already-executed
 * migration's text and is registered as partially handled in the
 * build note. These tests pin the new audit columns, the no-fabricated
 * -default rule, the write-path wiring, and the type-alignment gates.
 */
class R2P3005D02CompensationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(string $file): Migration
    {
        return require database_path('migrations/' . $file);
    }

    public function test_f_d_02_62_outbox_has_actor_type_without_fabricated_default(): void
    {
        $this->assertTrue(Schema::hasColumn('suzu_relay_config_outbox', 'actor_type'));

        $outboxId = (int) DB::table('suzu_relay_config_outbox')->insertGetId([
            'machine_id' => 1,
            'version' => 1,
            'config_hash' => str_repeat('a', 64),
            'payload' => '{}',
            'status' => 'pending',
            'created_by' => 7,
            'created_at' => now(),
        ]);

        $migration = $this->migration('2026_12_23_000201_add_actor_type_to_suzu_relay_config_outbox.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('suzu_relay_config_outbox', 'actor_type'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('suzu_relay_config_outbox', 'actor_type'));

        // Pre-compensation rows stay NULL (unknown), never fabricated.
        $this->assertNull(
            DB::table('suzu_relay_config_outbox')->where('id', $outboxId)->value('actor_type')
        );

        $migration->up(); // idempotent
        $this->assertTrue(Schema::hasColumn('suzu_relay_config_outbox', 'actor_type'));
    }

    public function test_f_d_02_62_outbox_write_paths_record_actor_type(): void
    {
        // Wiring pin: both RelayConfigService outbox write paths
        // (publish and rollback-republish) must pass the service's
        // $actorType through. A dropped wiring line fails this test
        // even though the schema column still exists.
        $source = file_get_contents(app_path('Services/Relay/RelayConfigService.php'));
        $this->assertSame(2, substr_count($source, "'actor_type' => \$actorType,"));
    }

    public function test_f_d_02_64_port_rotation_log_has_actor_columns_without_fabricated_default(): void
    {
        $this->assertTrue(Schema::hasColumn('suzu_port_rotation_logs', 'actor_type'));
        $this->assertTrue(Schema::hasColumn('suzu_port_rotation_logs', 'actor_id'));

        $logId = (int) DB::table('suzu_port_rotation_logs')->insertGetId([
            'user_id' => 42,
            'assignment_type' => 'kit',
            'assignment_id' => 3,
            'detail' => '{}',
            'created_at' => now(),
        ]);

        $migration = $this->migration('2026_12_23_000202_add_actor_columns_to_suzu_port_rotation_logs.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('suzu_port_rotation_logs', 'actor_type'));
        $this->assertFalse(Schema::hasColumn('suzu_port_rotation_logs', 'actor_id'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('suzu_port_rotation_logs', 'actor_type'));
        $this->assertTrue(Schema::hasColumn('suzu_port_rotation_logs', 'actor_id'));

        $row = DB::table('suzu_port_rotation_logs')->where('id', $logId)->first();
        $this->assertNull($row->actor_type);
        $this->assertNull($row->actor_id);

        $migration->up(); // idempotent
    }

    public function test_f_d_02_64_port_rotation_write_path_records_actor(): void
    {
        // Wiring pin: PortRotationService must write the explicit
        // actor pair for the customer-initiated rotation.
        $source = file_get_contents(app_path('Services/Machine/PortRotationService.php'));
        $this->assertStringContainsString("'actor_type' => 'user',", $source);
        $this->assertStringContainsString("'actor_id' => \$user->id,", $source);
    }

    public function test_f_d_02_72_traffic_batches_up_refuses_negative_server_id_before_ddl(): void
    {
        $batchId = (int) DB::table('suzu_traffic_batches')->insertGetId([
            'batch_hash' => str_repeat('b', 64),
            'server_id' => -1,
            'processor' => 'traffic_fetch',
            'created_at' => time(),
        ]);

        $migration = $this->migration('2026_12_23_000203_align_traffic_batches_server_id.php');
        try {
            $migration->up();
            $this->fail('up() accepted a negative server_id for the unsigned widening');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('F-D-02-72', $e->getMessage());
        }

        DB::table('suzu_traffic_batches')->where('id', $batchId)->delete();
        $migration->up();
        $migration->up(); // idempotent re-run
    }

    public function test_f_d_02_72_traffic_batches_down_refuses_overflow_and_round_trips_values(): void
    {
        $batchId = (int) DB::table('suzu_traffic_batches')->insertGetId([
            'batch_hash' => str_repeat('c', 64),
            'server_id' => 3000000000,
            'processor' => 'traffic_fetch',
            'created_at' => time(),
        ]);

        $migration = $this->migration('2026_12_23_000203_align_traffic_batches_server_id.php');
        try {
            $migration->down();
            $this->fail('down() accepted a >int32 server_id for the signed rollback');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('F-D-02-72', $e->getMessage());
        }

        DB::table('suzu_traffic_batches')->where('id', $batchId)->update(['server_id' => 42]);
        $migration->down();
        $migration->up();

        $this->assertSame(42, (int) DB::table('suzu_traffic_batches')->where('id', $batchId)->value('server_id'));
    }
}
