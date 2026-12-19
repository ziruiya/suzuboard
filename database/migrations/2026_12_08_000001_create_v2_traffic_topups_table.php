<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 追加流量 (traffic topup, 2026-12-08): self-service +100 GiB grant that
 * lives only for the remainder of the user's current traffic cycle.
 *
 * One row per claim. status='applied' rows are the live grants; a row is
 * closed (status='deducted') by TrafficResetService::performReset() in
 * the same transaction that closes the cycle, or by the claim-time
 * stale-record reconciliation in TrafficTopupService. deducted_amount
 * records how many bytes were actually taken back (0 when a purchase /
 * plan change had already overwritten transfer_enable with the new plan
 * base — close_reason='superseded').
 *
 * No unique key on (user_id, cycle_end_at): an admin manual reset plus
 * a `reset:traffic --force` recalculation can legitimately make the
 * same cycle_end_at the current cycle anchor again after a row was
 * closed, and a unique key would then reject a valid second-cycle
 * claim. Serialization is provided by the user row lock + the applied
 * status check inside TrafficTopupService::claim().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('v2_traffic_topups', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('amount_bytes');
            $table->string('status', 16)->default('applied');
            $table->unsignedBigInteger('cycle_end_at');
            $table->unsignedBigInteger('deducted_amount')->nullable();
            $table->string('close_reason', 16)->nullable();
            $table->string('closed_trigger', 16)->nullable();
            $table->unsignedBigInteger('closed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
            $table->index(['user_id', 'cycle_end_at']);
        });
    }

    public function down(): void
    {
        // R2 (GPT MUSTFIX M-09): dropping this table while live
        // ('applied') grants exist would orphan free quota that the
        // pre-topup code (v1.4.45) can neither settle nor exclude
        // from the surplus money path. Refuse the rollback until
        // the applied records are settled or otherwise accounted
        // for — see the R2 rollback runbook
        // (traffic-topup-20261208/r2-review/ROLLBACK-PLAN.md).
        if (Schema::hasTable('v2_traffic_topups')
            && DB::table('v2_traffic_topups')->where('status', 'applied')->exists()) {
            throw new \RuntimeException(
                'v2_traffic_topups still holds applied grants; settle them before rollback (see ROLLBACK-PLAN.md).'
            );
        }
        // migration-guard: exempt - down() rollback drops table 'v2_traffic_topups' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('v2_traffic_topups');
    }
};
