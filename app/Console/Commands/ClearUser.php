<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class ClearUser extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'clear:user {--dry-run : Only report how many users would be deleted; delete nothing} {--force : Actually delete the matched users}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '清理用户';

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
    public function handle(): int
    {
        $builder = User::where('plan_id', NULL)
            ->where('transfer_enable', 0)
            ->where('expired_at', 0)
            ->where('last_login_at', NULL)
            // F-TP-24-21: staff accounts are never disposable
            // empty accounts, whatever their fund columns say.
            ->where('is_admin', 0)
            ->where('is_staff', 0)
            ->where(function ($query) {
                // Only an exactly-zero (or unset) balance is "no
                // funds": a negative balance is money the user
                // OWES, not an empty account.
                $query->where('balance', 0)
                    ->orWhereNull('balance');
            })
            ->where(function ($query) {
                $query->where('commission_balance', 0)
                    ->orWhereNull('commission_balance');
            });
        $count = $builder->count();
        $this->info("匹配到{$count}位没有任何数据的用户");
        if ($this->option('dry-run') || !$this->option('force')) {
            $this->warn('未删除任何用户：本命令默认只预览，实际删除请加 --force 运行（--dry-run 仅预览，即使同时给出 --force 也不删除）');

            return self::SUCCESS;
        }
        // F-P-01-23: delete per model, not via the query builder —
        // a builder delete() fires no Eloquent model events, so data
        // cleaned up by model observers/listeners was left behind as
        // orphan records. Selection criteria are unchanged.
        $deleted = 0;
        foreach ($builder->get() as $user) {
            if ($user->delete()) {
                $deleted++;
            }
        }
        $this->info("已删除{$deleted}位没有任何数据的用户");

        return self::SUCCESS;
    }
}
