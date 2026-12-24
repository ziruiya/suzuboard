<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MigrateFromV2b extends Command
{
    protected $signature = 'migrateFromV2b {version?} {--force : Skip the confirmation prompt (explicit opt-in for scripted runs)}';
    protected $description = '供不同版本V2b迁移到本项目的脚本';

    public function handle()
    {
        $version = $this->argument('version');
        if($version === 'config'){
            $this->MigrateV2ConfigToV2Settings();
            return;
        }

        // Define your SQL commands based on versions
        $sqlCommands = [
            'dev231027' => [
                // SQL commands for version Dev 2023/10/27
                'ALTER TABLE v2_order ADD COLUMN surplus_order_ids TEXT NULL;',
                'ALTER TABLE v2_plan DROP COLUMN daily_unit_price, DROP COLUMN transfer_unit_price;',
                'ALTER TABLE v2_server_hysteria DROP COLUMN ignore_client_bandwidth, DROP COLUMN obfs_type;'
            ],            
            '1.7.4' => [
                'CREATE TABLE `v2_server_vless` ( 
                    `id` INT AUTO_INCREMENT PRIMARY KEY, 
                    `group_id` TEXT NOT NULL, 
                    `route_id` TEXT NULL, 
                    `name` VARCHAR(255) NOT NULL,
                    `parent_id` INT NULL, 
                    `host` VARCHAR(255) NOT NULL, 
                    `port` INT NOT NULL, 
                    `server_port` INT NOT NULL, 
                    `tls` BOOLEAN NOT NULL, 
                    `tls_settings` TEXT NULL, 
                    `flow` VARCHAR(64) NULL, 
                    `network` VARCHAR(11) NOT NULL, 
                    `network_settings` TEXT NULL, 
                    `tags` TEXT NULL, 
                    `rate` VARCHAR(11) NOT NULL, 
                    `show` BOOLEAN DEFAULT 0, 
                    `sort` INT NULL, 
                    `created_at` INT NOT NULL, 
                    `updated_at` INT NOT NULL
                );'
            ],
            '1.7.3' => [
                'ALTER TABLE `v2_stat_order` RENAME TO `v2_stat`;',
                "ALTER TABLE `v2_stat` CHANGE COLUMN order_amount paid_total INT COMMENT '订单合计';",
                "ALTER TABLE `v2_stat` CHANGE COLUMN order_count paid_count INT COMMENT '邀请佣金';",
                "ALTER TABLE `v2_stat` CHANGE COLUMN commission_amount commission_total INT COMMENT '佣金合计';",
                "ALTER TABLE `v2_stat`
                    ADD COLUMN order_count INT NULL,
                    ADD COLUMN order_total INT NULL,
                    ADD COLUMN register_count INT NULL,
                    ADD COLUMN invite_count INT NULL,
                    ADD COLUMN transfer_used_total VARCHAR(32) NULL;
                ",  
                "CREATE TABLE `v2_log` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `title` TEXT NOT NULL,
                    `level` VARCHAR(11) NULL,
                    `host` VARCHAR(255) NULL,
                    `uri` VARCHAR(255) NOT NULL,
                    `method` VARCHAR(11) NOT NULL,
                    `data` TEXT NULL,
                    `ip` VARCHAR(128) NULL,
                    `context` TEXT NULL,
                    `created_at` INT NOT NULL,
                    `updated_at` INT NOT NULL
                );",
                'CREATE TABLE `v2_server_hysteria` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `group_id` VARCHAR(255) NOT NULL,
                    `route_id` VARCHAR(255) NULL,
                    `name` VARCHAR(255) NOT NULL,
                    `parent_id` INT NULL,
                    `host` VARCHAR(255) NOT NULL,
                    `port` VARCHAR(11) NOT NULL,
                    `server_port` INT NOT NULL,
                    `tags` VARCHAR(255) NULL,
                    `rate` VARCHAR(11) NOT NULL,
                    `show` BOOLEAN DEFAULT FALSE,
                    `sort` INT NULL,
                    `up_mbps` INT NOT NULL,
                    `down_mbps` INT NOT NULL,
                    `server_name` VARCHAR(64) NULL,
                    `insecure` BOOLEAN DEFAULT FALSE,
                    `created_at` INT NOT NULL,
                    `updated_at` INT NOT NULL
                );',
                "CREATE TABLE `v2_server_vless` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY, 
                    `group_id` TEXT NOT NULL, 
                    `route_id` TEXT NULL, 
                    `name` VARCHAR(255) NOT NULL, 
                    `parent_id` INT NULL, 
                    `host` VARCHAR(255) NOT NULL, 
                    `port` INT NOT NULL, 
                    `server_port` INT NOT NULL, 
                    `tls` BOOLEAN NOT NULL, 
                    `tls_settings` TEXT NULL, 
                    `flow` VARCHAR(64) NULL, 
                    `network` VARCHAR(11) NOT NULL, 
                    `network_settings` TEXT NULL, 
                    `tags` TEXT NULL, 
                    `rate` VARCHAR(11) NOT NULL, 
                    `show` BOOLEAN DEFAULT FALSE, 
                    `sort` INT NULL, 
                    `created_at` INT NOT NULL, 
                    `updated_at` INT NOT NULL
                );",
            ],
            'wyx2685' => [
                "ALTER TABLE `v2_plan` DROP COLUMN `device_limit`;",
                "ALTER TABLE `v2_server_hysteria` DROP COLUMN `version`, DROP COLUMN `obfs`, DROP COLUMN `obfs_password`;",
                "ALTER TABLE `v2_server_trojan` DROP COLUMN `network`, DROP COLUMN `network_settings`;",
                "ALTER TABLE `v2_user` DROP COLUMN `device_limit`;"
            ]
        ];

        if (!$version) {
            $version = $this->choice('请选择你迁移前的V2board版本:', array_keys($sqlCommands));
        }

        if (array_key_exists($version, $sqlCommands)) {

            // F-P-02-01: the statements below are destructive DDL
            // (DROP COLUMN / RENAME / CREATE) against production tables
            // and cannot be rolled back (DDL implicit commit, see the
            // FIX-P11 note below). Require an explicit confirmation -
            // an interactive confirm(), or --force for scripted runs -
            // matching the guard strength of reset:user / send:remindMail,
            // so a mistyped version argument cannot mutate the schema
            // unconfirmed.
            if (!$this->option('force') && !$this->confirm("即将对生产数据库执行版本 {$version} 的破坏性 DDL（DROP/RENAME/CREATE，隐式提交不可回滚），确认继续？")) {
                $this->error('未确认，已中止：未执行任何 DDL。脚本化调用请显式传 --force。');
                return self::FAILURE;
            }

            // FIX-P11 (F-P-02-5): these are DDL statements; MySQL commits
            // DDL implicitly, so no transaction can roll them back. Track
            // exactly which statements were applied and report them on
            // failure instead of claiming a rollback that does not exist,
            // and surface the failure through the exit code.
            $applied = [];
            $skipped = [];
            try {
                foreach ($sqlCommands[$version] as $sqlCommand) {
                    // F-P-02-02: apply idempotently. DDL cannot roll back,
                    // so a re-run after a partial success must skip the
                    // statements whose effect is already present instead
                    // of dying on the first already-applied statement.
                    if ($this->applyIdempotent($sqlCommand)) {
                        $applied[] = $sqlCommand;
                    } else {
                        $skipped[] = $sqlCommand;
                    }
                }
                foreach ($skipped as $sqlCommand) {
                    $this->warn('  [skipped - already applied] ' . $sqlCommand);
                }

                $this->info('1️⃣、数据库差异矫正成功');

                // 初始化数据库迁移
                $this->call('db:seed', ['--class' => 'LegacyMigrationsTableSeeder']);
                $this->info('2️⃣、数据库迁移记录初始化成功');

                $this->call('xboard:update');
                $this->info('3️⃣、更新成功');

                $this->info("🎉：成功从 $version 迁移到Xboard");
                return self::SUCCESS;
            } catch (\Exception $e) {
                $this->error('迁移失败: ' . $e->getMessage());
                $this->error(sprintf(
                    '已执行 %d/%d 条 DDL 且无法自动回滚（DDL 隐式提交），重跑前请先核对以下语句的实际状态:',
                    count($applied),
                    count($sqlCommands[$version])
                ));
                foreach ($applied as $sqlCommand) {
                    $this->error('  [applied] ' . $sqlCommand);
                }
                return self::FAILURE;
            }


        } else {
            $this->error("你所输入的版本未找到");
            return self::FAILURE;
        }
    }

    /**
     * F-P-02-02: execute one DDL statement idempotently.
     *
     * Returns true when a statement was executed, false when every
     * effect it describes was already present (statement skipped).
     * Only the statement shapes used by the version maps above are
     * decomposed (CREATE TABLE / RENAME TO / ADD|DROP|CHANGE COLUMN);
     * anything else is executed verbatim.
     */
    private function applyIdempotent(string $sql): bool
    {
        $trimmed = trim($sql);

        if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?/i', $trimmed, $m)) {
            if (Schema::hasTable($m[1])) {
                return false;
            }
            $idempotent = preg_replace('/^CREATE\s+TABLE\s+(?!IF\s+NOT\s+EXISTS)/i', 'CREATE TABLE IF NOT EXISTS ', $trimmed, 1);
            DB::statement($idempotent);
            return true;
        }

        if (preg_match('/^ALTER\s+TABLE\s+`?(\w+)`?\s+RENAME\s+TO\s+`?(\w+)`?/i', $trimmed, $m)) {
            if (!Schema::hasTable($m[1]) && Schema::hasTable($m[2])) {
                return false;
            }
            DB::statement($trimmed);
            return true;
        }

        if (preg_match('/^ALTER\s+TABLE\s+(`?\w+`?)\s+(.+)$/is', $trimmed, $m)) {
            $tableToken = $m[1];
            $table = trim($tableToken, '`');
            $kept = [];
            foreach ($this->splitTopLevelClauses($m[2]) as $clause) {
                $clause = trim($clause);
                if (preg_match('/^ADD\s+COLUMN\s+`?(\w+)`?/i', $clause, $cm)) {
                    if (!Schema::hasColumn($table, $cm[1])) {
                        $kept[] = $clause;
                    }
                    continue;
                }
                if (preg_match('/^DROP\s+COLUMN\s+`?(\w+)`?/i', $clause, $cm)) {
                    if (Schema::hasColumn($table, $cm[1])) {
                        $kept[] = $clause;
                    }
                    continue;
                }
                if (preg_match('/^CHANGE\s+COLUMN\s+`?(\w+)`?\s+`?(\w+)`?/i', $clause, $cm)) {
                    if (!Schema::hasColumn($table, $cm[1]) && Schema::hasColumn($table, $cm[2])) {
                        continue;
                    }
                    $kept[] = $clause;
                    continue;
                }
                $kept[] = $clause;
            }
            if ($kept === []) {
                return false;
            }
            DB::statement('ALTER TABLE ' . $tableToken . ' ' . implode(', ', $kept));
            return true;
        }

        DB::statement($trimmed);
        return true;
    }

    /** Split an ALTER clause list on commas that sit outside parentheses/quotes. */
    private function splitTopLevelClauses(string $body): array
    {
        $parts = [];
        $depth = 0;
        $quote = null;
        $current = '';
        $len = strlen($body);
        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
            if ($quote !== null) {
                $current .= $ch;
                if ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $current .= $ch;
                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            }
            if ($ch === ',' && $depth === 0) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        if (trim($current) !== '') {
            $parts[] = $current;
        }
        return $parts;
    }

    public function MigrateV2ConfigToV2Settings()
    {
        Artisan::call('config:clear');
        $configValue = config('v2board') ?? [];

        foreach ($configValue as $k => $v) {
            // 检查记录是否已存在
            $existingSetting = Setting::where('name', $k)->first();

            // 记录已存在则跳过；不存在才插入
            if ($existingSetting) {
                $this->warn("配置 {$k} 在数据库已经存在， 忽略");
                continue;
            }
            Setting::create([
                'name' => $k,
                'value' => is_array($v)? json_encode($v) : $v,
            ]);
            $this->info("配置 {$k} 迁移成功");
        }
        Artisan::call('config:cache');

        $this->info('所有配置迁移完成');
    }
}
