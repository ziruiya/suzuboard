<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class XboardRollback extends Command
{
    protected $signature = 'xboard:rollback {--step=1 : number of migration batches to roll back} {--force : skip the interactive confirmation}';

    protected $description = 'xboard 回滚';

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * D-P1-07: verify the rollback result instead of always reporting
     * whatever migrate:rollback printed.
     */
    public function handle()
    {
        $step = (int) $this->option('step');
        if ($step < 1) {
            $this->error('--step 必须为正整数。');
            return self::FAILURE;
        }
        $isTty = $this->input->isInteractive() && function_exists('stream_isatty') && @stream_isatty(STDIN);
        if (!$this->option('force') && $isTty
            && !$this->confirm("即将回滚最近 {$step} 个迁移批次，确定继续？", false)) {
            $this->info('已取消回滚。');
            return self::SUCCESS;
        }
        try {
            $before = Schema::hasTable('migrations')
                ? \DB::table('migrations')->count()
                : null;
        } catch (\Throwable $e) {
            $this->error('回滚前读回 migrations 失败：' . $e->getMessage());
            return self::FAILURE;
        }
        $this->info('正在回滚数据库请稍等...');
        try {
            $code = \Artisan::call("migrate:rollback", ['--step' => $step]);
        } catch (\Throwable $e) {
            $this->error('数据库回滚失败：' . $e->getMessage());
            return self::FAILURE;
        }
        $this->info(\Artisan::output());
        if ($code !== 0) {
            $this->error("数据库回滚失败（退出码 {$code}）。");
            return self::FAILURE;
        }
        // D-P1-07 verification: read the migrations table back — the row
        // count must have decreased, otherwise the rollback did not land
        // no matter what the sub-command printed.
        if ($before !== null) {
            $after = \DB::table('migrations')->count();
            if ($after >= $before) {
                $this->error("回滚后读回失败：migrations 记录数未减少（{$before} → {$after}）。");
                return self::FAILURE;
            }
            $this->info("回滚读回校验通过：migrations {$before} → {$after}。");
        }
        $this->info('回滚完毕。');
        return self::SUCCESS;
    }
}
