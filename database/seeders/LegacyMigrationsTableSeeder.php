<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LegacyMigrationsTableSeeder extends Seeder
{

    /**
     * 旧版数据库迁移记录初始化
     *
     * @return void
     */
    public function run()
    {
        // F-D-04-51: a failed migrate:install must not be swallowed.
        // Without the migrations repository the inserts below would
        // fail against a missing/half-initialised table and the real
        // error would be invisible, so log it and abort loudly.
        try {
            \Artisan::call("migrate:install");
        } catch (\Throwable $e) {
            Log::error('OriginV2bMigrationsTableSeeder: migrate:install failed; aborting before writing migration records.', [
                'exception' => $e->getMessage(),
            ]);
            throw $e;
        }

        // F-D-04-52: idempotent and transactional. The previous
        // version inserted hard-coded ids 1-24 unconditionally:
        // re-running it died on the primary key, and a partial run
        // left a forged, half-written migration history. Rows are
        // now keyed by migration name (ids are left to the table's
        // auto-increment), names that are already recorded are
        // skipped, and the whole set is written in one transaction
        // so the history is either complete or absent.
        $migrations = [
            '2019_08_19_000000_create_failed_jobs_table',
            '2023_08_07_205816_create_v2_commission_log_table',
            '2023_08_07_205816_create_v2_coupon_table',
            '2023_08_07_205816_create_v2_invite_code_table',
            '2023_08_07_205816_create_v2_knowledge_table',
            '2023_08_07_205816_create_v2_log_table',
            '2023_08_07_205816_create_v2_mail_log_table',
            '2023_08_07_205816_create_v2_notice_table',
            '2023_08_07_205816_create_v2_order_table',
            '2023_08_07_205816_create_v2_payment_table',
            '2023_08_07_205816_create_v2_plan_table',
            '2023_08_07_205816_create_v2_server_group_table',
            '2023_08_07_205816_create_v2_server_hysteria_table',
            '2023_08_07_205816_create_v2_server_route_table',
            '2023_08_07_205816_create_v2_server_shadowsocks_table',
            '2023_08_07_205816_create_v2_server_trojan_table',
            '2023_08_07_205816_create_v2_server_vless_table',
            '2023_08_07_205816_create_v2_server_vmess_table',
            '2023_08_07_205816_create_v2_stat_server_table',
            '2023_08_07_205816_create_v2_stat_table',
            '2023_08_07_205816_create_v2_stat_user_table',
            '2023_08_07_205816_create_v2_ticket_message_table',
            '2023_08_07_205816_create_v2_ticket_table',
            '2023_08_07_205816_create_v2_user_table',
        ];

        DB::transaction(function () use ($migrations): void {
            foreach ($migrations as $migration) {
                if (DB::table('migrations')->where('migration', $migration)->exists()) {
                    continue;
                }
                DB::table('migrations')->insert([
                    'migration' => $migration,
                    'batch' => 1,
                ]);
            }
        });
    }
}
