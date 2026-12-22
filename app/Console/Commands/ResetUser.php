<?php

namespace App\Console\Commands;

use App\Models\Plan;
use App\Utils\Helper;
use Illuminate\Console\Command;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ResetUser extends Command
{
    protected $builder;
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reset:user';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '重置所有用户信息';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        if (!$this->confirm("确定要重置所有用户安全信息吗？")) {
            return;
        }
        ini_set('memory_limit', -1);
        // subtoken-grace V1.0 (R-01): the ops bulk reset is always secure
        // mode — every user's grace prev is cleared in the same transaction,
        // zero grace, one audit event per user, no notification mail.
        $service = app(\App\Services\SubscriptionTokenService::class);
        $users = User::all();
        // F-P-02-31: one user's failure must not abort the whole bulk
        // reset mid-way with no record of where it stopped. Isolate
        // each user, keep going, and finish with an explicit
        // succeeded/failed summary (failed users listed) plus a
        // FAILURE exit code when anything failed.
        $succeeded = 0;
        $failed = [];
        foreach ($users as $user)
        {
            try {
                $service->resetForBulk($user);
                $succeeded++;
                $this->info("已重置用户{$user->email}的安全信息");
            } catch (\Throwable $e) {
                $failed[] = $user->email;
                $this->error("重置用户{$user->email}失败: " . $e->getMessage());
            }
        }
        $this->info("重置完成：成功 {$succeeded} 人，失败 " . count($failed) . ' 人');
        if ($failed !== []) {
            $this->error('失败用户清单: ' . implode(', ', $failed));
            return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
