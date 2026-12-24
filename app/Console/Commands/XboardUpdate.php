<?php

namespace App\Console\Commands;

use App\Services\ThemeService;
use App\Services\UpdateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use App\Services\Plugin\PluginManager;

class XboardUpdate extends Command
{
    protected $signature = 'xboard:update';

    protected $description = 'xboard 更新';

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * D-P1-07: every step is verified. The first failing step aborts the
     * update with FAILURE; success is only reported after migrations,
     * default plugins, the version cache and (when one is configured) the
     * theme refresh have all completed and the schema reads back.
     */
    public function handle()
    {
        $this->info('正在导入数据库请稍等...');
        try {
            $migrateCode = Artisan::call("migrate", ['--force' => true]);
        } catch (\Throwable $e) {
            $this->error('数据库迁移失败：' . $e->getMessage());
            return self::FAILURE;
        }
        $this->info(Artisan::output());
        if ($migrateCode !== 0) {
            $this->error("数据库迁移失败（退出码 {$migrateCode}），更新中止。");
            return self::FAILURE;
        }

        try {
            if (!Schema::hasTable('migrations')) {
                $this->error('迁移后读回失败：migrations 表不存在，更新中止。');
                return self::FAILURE;
            }
        } catch (\Throwable $e) {
            $this->error('迁移后 schema 读回失败：' . $e->getMessage());
            return self::FAILURE;
        }

        $this->info('正在检查并安装默认插件...');
        try {
            PluginManager::installDefaultPlugins();
        } catch (\Throwable $e) {
            $this->error('默认插件安装失败：' . $e->getMessage());
            return self::FAILURE;
        }
        $this->info('默认插件检查完成');

        $updateService = new UpdateService();
        try {
            $updateService->updateVersionCache();
        } catch (\Throwable $e) {
            $this->error('版本缓存刷新失败：' . $e->getMessage());
            return self::FAILURE;
        }
        if (!Cache::has(UpdateService::CACHE_VERSION)) {
            $this->error('版本缓存刷新后读回失败，更新中止。');
            return self::FAILURE;
        }

        // refreshCurrentTheme() returns false both for "no theme configured"
        // (benign, nothing to refresh) and for a failed refresh of a
        // configured theme; only the latter fails the update.
        if (admin_setting('current_theme')) {
            $themeService = app(ThemeService::class);
            if (!$themeService->refreshCurrentTheme()) {
                $this->error('当前主题刷新失败，更新中止。');
                return self::FAILURE;
            }
        }

        $queueRestarted = false;
        if (config('queue.default') === 'sync') {
            $this->info('horizon:terminate skipped (sync queue, no workers to terminate).');
        } else {
            try {
                Artisan::call('horizon:terminate');
                $queueRestarted = true;
            } catch (\Throwable $e) {
                $this->warn('horizon:terminate skipped: ' . $e->getMessage());
            }
        }
        $this->info($queueRestarted
            ? '更新完毕，队列服务已重启，你无需进行任何操作。'
            : '更新完毕。注意：队列服务未重启（sync 队列或 horizon:terminate 未执行），如使用队列请手动重启。');
        return self::SUCCESS;
    }
}
