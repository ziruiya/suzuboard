<?php

use App\Models\Plan;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-003 / F-D-01-30: forward compensation for
 * 2025_01_13_000000_convert_order_period_fields (executed migration,
 * never edited).
 *
 * Defect: that migration converted v2_order.period from the legacy
 * price-field names (month_price, ...) to the current period values
 * (monthly, ...), but when it found records it could not convert it
 * only wrote a Log::warning and still reported success - dirty
 * period values silently entered the billing logic that reads the
 * new values. There was no failure gate.
 *
 * This migration installs that gate, forward: it asserts that every
 * v2_order.period value belongs to the current valid set (the
 * Plan::PERIOD_* constants plus the traffic_topup marker period,
 * which is a legitimate order stamp per Plan::PERIOD_TRAFFIC_TOPUP).
 * If any other value is present - a legacy name the 2025_01_13
 * conversion missed, or any unknown string - the migration throws
 * BEFORE anything else in the deploy proceeds, surfacing the exact
 * offending values and row counts instead of a buried log line.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no copy, no transform, no writes -
 *    this is a read-only assertion.
 * 2. Assertions before drop: no destructive statement at all.
 * 3. down() backfill: down() is a documented no-op; up() created
 *    nothing and changed nothing, so there is nothing to restore.
 * 4. Ownership: nothing is dropped or deleted by either direction.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('v2_order') || !Schema::hasColumn('v2_order', 'period')) {
            return;
        }

        $valid = array_values(array_unique(array_merge(
            array_values(Plan::LEGACY_PERIOD_MAPPING),
            [Plan::PERIOD_TRAFFIC_TOPUP]
        )));

        $offenders = DB::table('v2_order')
            ->selectRaw('period, COUNT(*) as row_count')
            ->whereNotNull('period')
            ->whereNotIn('period', $valid)
            ->groupBy('period')
            ->orderBy('period')
            ->get();

        if ($offenders->isNotEmpty()) {
            $summary = $offenders
                ->map(fn ($row) => "'" . $row->period . "' x" . $row->row_count)
                ->implode(', ');
            throw new RuntimeException(
                'R2-P3-003/F-D-01-30: v2_order still holds period values outside the converted set '
                . '(' . $summary . '). The 2025_01_13 conversion left these unconverted and only '
                . 'logged a warning. Convert or retire them operationally before deploying; '
                . 'no data has been modified.'
            );
        }
    }

    public function down(): void
    {
        // Documented no-op: up() is a read-only assertion gate and
        // created/changed nothing, so there is nothing to roll back.
    }
};
