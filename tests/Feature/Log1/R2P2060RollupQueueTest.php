<?php

namespace Tests\Feature\Log1;

use App\Services\Log1\Rollups;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * R2-P2-060 / F-P-22-07: Rollups::run() must not let a window whose only
 * rollup_pending rows carry a status the closing update cannot clear
 * (here: expired) monopolise the queue. Before the fix the queue took
 * min(window) over rollup_pending regardless of status, recomputed that
 * window $limit times, reported it as processed, and never reached the
 * later applied window.
 */
class R2P2060RollupQueueTest extends TestCase
{
    use RefreshDatabase;

    private function inboxRow(string $window, string $status, bool $pending): void
    {
        DB::table('log_m1_inbox')->insert([
            'node_id' => 77,
            'agent_generation' => 3,
            'window_start_utc' => $window,
            'received_at' => '2026-12-23 11:00:00',
            'digest' => hash('sha256', $window . $status),
            'dropped_total' => 0,
            'observed_connections' => 0,
            'categories' => null,
            'report_rows' => null,
            'status' => $status,
            'rollup_pending' => $pending,
            'mark_pending' => false,
        ]);
    }

    public function test_unprocessable_status_window_does_not_starve_later_windows(): void
    {
        $now = CarbonImmutable::parse('2026-12-23T12:00:00Z');
        $stuck = '2026-12-23 11:00:00';
        $later = '2026-12-23 11:05:00';
        $this->inboxRow($stuck, 'expired', true);
        $this->inboxRow($later, 'applied', true);

        $processed = app(Rollups::class)->run($now, 10);

        $this->assertSame(1, $processed, 'only the applied window may be counted as processed');
        $this->assertFalse((bool) DB::table('log_m1_inbox')
            ->where('window_start_utc', $later)->value('rollup_pending'));
        $this->assertTrue((bool) DB::table('log_m1_inbox')
            ->where('window_start_utc', $stuck)->value('rollup_pending'),
            'the expired row is not ours to clear; it must simply not be selected');
    }
}
