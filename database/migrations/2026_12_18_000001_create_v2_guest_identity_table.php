<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guest support channel (2026-12-18): identity marker for the shadow
 * accounts created when an unauthenticated visitor leaves a message
 * through the floating support widget.
 *
 * A row in this table is the ONLY thing that distinguishes a guest
 * support identity from a regular registered account: the account
 * itself is an ordinary v2_user row (so the ticket transport and the
 * Telegram ticket bridge keep working unchanged), and deleting the
 * marker row is exactly what "conversion" to a full account means at
 * registration time. No columns are added to v2_user or v2_ticket.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('v2_guest_identity')) {
            return;
        }

        Schema::create('v2_guest_identity', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id');
            $table->string('email', 191);
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');

            $table->unique('user_id', 'v2_guest_identity_user_uq');
            $table->index('email', 'v2_guest_identity_email_idx');
        });
    }

    public function down(): void
    {
        // Non-destructive rollback: archive by rename, mirroring the
        // convention of the other 2026-12 suzu migrations.
        if (!Schema::hasTable('v2_guest_identity')) {
            return;
        }
        Schema::rename('v2_guest_identity', 'v2_guest_identity_arc_20261218000001');
    }
};
