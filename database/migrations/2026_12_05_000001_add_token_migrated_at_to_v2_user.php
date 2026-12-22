<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 订阅链接迁移卡双 bug 修复 (2026-12-05): 「已迁移」状态落库。
 *
 * 此前系统没有任何字段记录用户是否已完成订阅链接迁移：getSubscribe
 * 只返回宽限倒计时与管理员重置通知，前端迁移卡无条件渲染——用户做完
 * 安全重置、刷新后仍被提示迁移。本迁移给 v2_user 加 token_migrated_at
 * (unix 秒)，由 SubscriptionTokenService::rotate() 在每次轮换时同事务
 * 写入；判定 (getSubscribe 的 token_migration.needed) 与签发从此同口径。
 *
 * 回填：SG (subtoken-grace) 自 2026-11-30 上线后，所有轮换都记有审计
 * 事件 (保留 180 天)，凡有 reset_* 事件的用户按其最晚事件时间回填。
 * 显式排除巡检账号 (红线：不动其任何字段值)；其 user id 是部署专属
 * 数据，只从环境变量 SUZU_ENDPOINT_PROBE_USER_ID 读取，仓库不写死。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            $table->unsignedInteger('token_migrated_at')->nullable()->after('prev_token_expires_at');
        });

        // Query-builder form (no driver-specific UPDATE..JOIN syntax) so
        // the migration runs identically on MySQL in production and on
        // SQLite in the test suite. The user base is small; a per-user
        // update loop is intentional and keeps the configured patrol
        // account (SUZU_ENDPOINT_PROBE_USER_ID) untouched.
        $patrolUserId = (int) env('SUZU_ENDPOINT_PROBE_USER_ID', 0);
        $lastResets = DB::table('suzu_token_security_events')
            ->whereIn('event_type', ['reset_grace', 'reset_secure', 'reset_admin', 'reset_bulk'])
            ->groupBy('user_id')
            ->selectRaw('user_id, MAX(created_at) AS last_reset_at')
            ->get();
        foreach ($lastResets as $row) {
            if ($patrolUserId > 0 && (int) $row->user_id === $patrolUserId) {
                continue;
            }
            DB::table('v2_user')
                ->where('id', $row->user_id)
                ->whereNull('token_migrated_at')
                ->update(['token_migrated_at' => (int) $row->last_reset_at]);
        }
    }

    public function down(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (token_migrated_at); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('token_migrated_at');
        });
    }
};
