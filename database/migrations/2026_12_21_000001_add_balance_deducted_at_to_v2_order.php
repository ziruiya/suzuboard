<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BALANCE-CAP-20261221: durable settlement marker for an order's
 * balance portion.
 *
 * balance_deducted_at (unix time) records when the order's recorded
 * balance_amount was actually deducted from the user's balance. Under
 * the checkout-settlement flow the deduction happens in
 * OrderService::settleBalanceAtCheckout(); for orders created before
 * that flow existed (deduct-at-creation), settlement stamps the
 * marker from the order's creation time after proving the legacy
 * deduction in the balance ledger. Null means: no balance money has
 * moved for this order — cancel() must refund nothing and the
 * evidence-less free path in applyPayment() must not fulfil on a
 * recorded balance_amount.
 *
 * Author checklist (database/migrations/README.md):
 * 1. Copy field reconciliation - none.
 * 2. Assertions before drop - nothing is dropped.
 * 3. down() - intentionally empty (INV-07 retention).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('v2_order', 'balance_deducted_at')) {
            Schema::table('v2_order', function (Blueprint $table) {
                $table->bigInteger('balance_deducted_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: retained on rollback (INV-07).
    }
};
