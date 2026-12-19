<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class XboardRollback extends Command
{
    protected $signature = 'xboard:rollback';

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
        $this->info('正在回滚数据库请稍等...');
        try {
            $code = \Artisan::call("migrate:rollback");
        } catch (\Throwable $e) {
            $this->error('数据库回滚失败：' . $e->getMessage());
            return self::FAILURE;
        }
        $this->info(\Artisan::output());
        if ($code !== 0) {
            $this->error("数据库回滚失败（退出码 {$code}）。");
            return self::FAILURE;
        }
        $this->info('回滚完毕。');
        return self::SUCCESS;
    }
}
