<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RETURN-HOSTFIX-20261221: record the checkout origin on each
 * payment attempt.
 *
 * return_origin (nullable string) holds the origin
 * (scheme://host[:port], nothing else) of the distribution name the
 * buyer checked out from, captured by PaymentService::pay() from the
 * checkout request and read back by the guest payment-return landing
 * to build its redirect. Attempts issued before this change keep
 * NULL and the landing falls back to the arrival host, exactly the
 * pre-fix behaviour. The column carries no money semantics: it is
 * never read by notify, verification or settlement paths.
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
        if (!Schema::hasColumn('suzu_order_payment_attempts', 'return_origin')) {
            Schema::table('suzu_order_payment_attempts', function (Blueprint $table) {
                $table->string('return_origin', 191)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: retained on rollback (INV-07).
    }
};
