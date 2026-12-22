<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F-P-12-38: widen v2_gift_card_code.code from 32 to 64 chars so
 * generated codes can carry 128 bits of entropy (prefix + 32 hex
 * chars) for any prefix in use. Widening is lossless for existing
 * codes; down() narrows back to 32, which is only safe while no
 * code longer than 32 chars exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('v2_gift_card_code')) {
            return;
        }
        Schema::table('v2_gift_card_code', function (Blueprint $table) {
            $table->string('code', 64)->change();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_gift_card_code')) {
            return;
        }
        Schema::table('v2_gift_card_code', function (Blueprint $table) {
            $table->string('code', 32)->change();
        });
    }
};
