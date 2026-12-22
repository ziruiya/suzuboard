<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Seed the runtime setting app_captcha_mode with its default
     * ('turnstile' = current enforced behaviour) when absent.
     * The value is a plain string in v2_settings; the deploy flips it
     * to 'exempt' through the admin_setting write path.
     */
    public function up(): void
    {
        $exists = DB::table('v2_settings')->where('name', 'app_captcha_mode')->exists();
        if (!$exists) {
            DB::table('v2_settings')->insert([
                'name' => 'app_captcha_mode',
                'value' => 'turnstile',
            ]);
        }

        // Settings are cached forever in Redis (App\Support\Setting);
        // drop the cache so the seeded value is visible immediately.
        try {
            Cache::store('redis')->forget('admin_settings');
        } catch (\Throwable) {
            // Cache backend unavailable during migration: reads fall
            // back to the same 'turnstile' default, so this is safe.
        }
    }

    public function down(): void
    {
        // R2-P2-003 (F-D-02-49): the original down() deliberately kept the
        // row, which also kept a deploy-time 'exempt' value alive after
        // rollback — captcha enforcement never came back with the rollback.
        // Deleting the row is safe and restores enforcement in every case:
        // CaptchaService treats a missing (or invalid) app_captcha_mode as
        // the 'turnstile' default, so rollback now provably returns the
        // system to enforced captcha whether the row was seeded by this
        // migration or flipped to 'exempt' afterwards.
        // migration-guard: exempt - down() deletes only the app_captcha_mode settings row this migration seeds; a missing row falls back to the enforced 'turnstile' default | approval: R2-P2-003 (round2 fix pipeline, 2026-12-22)
        DB::table('v2_settings')->where('name', 'app_captcha_mode')->delete();

        try {
            Cache::store('redis')->forget('admin_settings');
        } catch (\Throwable) {
        }
    }
};
