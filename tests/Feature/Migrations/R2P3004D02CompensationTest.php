<?php

namespace Tests\Feature\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * R2-P3-004 / D-02 compensation drills (isolated sqlite :memory: only,
 * via RefreshDatabase - never a real database).
 *
 * The two 2026_12_23_00010x migrations are the forward fixes for the
 * D-02 P3 findings whose live schema can still be corrected; every
 * other finding in the batch is sealed inside an already-executed
 * migration's text and is registered as partially handled in the
 * build note. These tests pin the precheck gates, the round trips
 * and the no-fabricated-default rule.
 */
class R2P3004D02CompensationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(string $file): Migration
    {
        return require database_path('migrations/' . $file);
    }

    private function makeGiftCode(int $templateId): int
    {
        return (int) DB::table('v2_gift_card_code')->insertGetId([
            'template_id' => $templateId,
            'code' => 'P3004-' . bin2hex(random_bytes(6)),
            'status' => 0,
            'usage_count' => 0,
            'max_usage' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    public function test_f_d_02_46_endpoint_changes_has_actor_type_without_fabricated_default(): void
    {
        // Post-chain state: the compensation migration added the column.
        $this->assertTrue(Schema::hasColumn('suzu_endpoint_changes', 'actor_type'));

        $changeId = (int) DB::table('suzu_endpoint_changes')->insertGetId([
            'contract_id' => 1,
            'action' => 'snapshot',
            'actor_id' => 7,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = $this->migration('2026_12_23_000102_add_actor_type_to_suzu_endpoint_changes.php');

        // Round trip: down() removes only its own column, up() restores it.
        $migration->down();
        $this->assertFalse(Schema::hasColumn('suzu_endpoint_changes', 'actor_type'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('suzu_endpoint_changes', 'actor_type'));

        // Pre-compensation rows must stay NULL (unknown), never a
        // fabricated 'admin'/'system' attribution.
        $this->assertNull(
            DB::table('suzu_endpoint_changes')->where('id', $changeId)->value('actor_type')
        );

        // up() is idempotent.
        $migration->up();
        $this->assertTrue(Schema::hasColumn('suzu_endpoint_changes', 'actor_type'));
    }

    public function test_f_d_02_02_gift_reference_up_refuses_negative_values_before_ddl(): void
    {
        $codeId = $this->makeGiftCode(-1);

        $migration = $this->migration('2026_12_23_000101_align_gift_card_reference_columns.php');
        try {
            $migration->up();
            $this->fail('up() accepted a negative template_id for the unsigned widening');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('F-D-02-02', $e->getMessage());
        }

        DB::table('v2_gift_card_code')->where('id', $codeId)->delete();
        $migration->up();
        $migration->up(); // idempotent re-run
    }

    public function test_f_d_02_02_gift_reference_down_refuses_overflow_and_round_trips_values(): void
    {
        $codeId = $this->makeGiftCode(42);
        $usageId = (int) DB::table('v2_gift_card_usage')->insertGetId([
            'code_id' => 3000000000,
            'template_id' => 42,
            'user_id' => 1,
            'rewards_given' => '{}',
            'created_at' => time(),
        ]);

        $migration = $this->migration('2026_12_23_000101_align_gift_card_reference_columns.php');
        try {
            $migration->down();
            $this->fail('down() accepted a >int32 code_id for the signed rollback');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('F-D-02-02', $e->getMessage());
        }

        DB::table('v2_gift_card_usage')->where('id', $usageId)->update(['code_id' => $codeId]);
        $migration->down();
        $migration->up();

        // Values survive the full round trip exactly.
        $this->assertSame(42, (int) DB::table('v2_gift_card_code')->where('id', $codeId)->value('template_id'));
        $this->assertSame($codeId, (int) DB::table('v2_gift_card_usage')->where('id', $usageId)->value('code_id'));
    }
}
