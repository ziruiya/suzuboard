<?php

namespace Tests\Feature\Log2;

use App\Services\Log2\ForensicInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * R2-P2-060 / F-P-22-13: effectiveM1Snapshot()'s fallback may only treat
 * status=applied M1 reports as evidence (the Rollups::users() rule).
 * Pending/superseded reports must not establish evidence_present.
 * (log_m1_inbox has one receipt per (node, generation, window), so each
 * status is exercised in turn.)
 */
class R2P2060ForensicEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private function snapshotWithStatus(string $status): array
    {
        DB::table('log_m1_inbox')->where('node_id', 555)->delete();
        DB::table('log_m1_inbox')->insert([
            'node_id' => 555,
            'agent_generation' => 7,
            'window_start_utc' => '2026-12-01 11:00:00',
            'received_at' => '2026-12-01 12:00:00',
            'digest' => hash('sha256', 'row-' . $status),
            'dropped_total' => 0,
            'observed_connections' => 1,
            'report_rows' => json_encode(['user_node_rows' => [[
                'user_id' => 21, 'observed_seconds' => 123,
            ]]], JSON_THROW_ON_ERROR),
            'status' => $status,
        ]);

        return app(ForensicInbox::class)
            ->effectiveM1Snapshot(555, 7, '2026-12-01 11:00:00');
    }

    public function test_only_applied_m1_reports_establish_evidence(): void
    {
        $pending = $this->snapshotWithStatus('pending');
        $this->assertArrayNotHasKey(21, $pending['by_user']);
        $this->assertSame([], $pending['receipts']);

        $superseded = $this->snapshotWithStatus('superseded');
        $this->assertArrayNotHasKey(21, $superseded['by_user']);
        $this->assertSame([], $superseded['receipts']);

        $expired = $this->snapshotWithStatus('expired');
        $this->assertArrayNotHasKey(21, $expired['by_user']);

        $applied = $this->snapshotWithStatus('applied');
        $this->assertTrue($applied['by_user'][21]['evidence_present']);
        $this->assertSame(123, $applied['by_user'][21]['observed_seconds']);
        $this->assertSame(['applied'], array_column($applied['receipts'], 'status'));
    }
}
