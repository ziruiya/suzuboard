<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\User;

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
        // F-P-02-32: do not lift the memory ceiling and do not load
        // the whole user table at once; stream by id like the other
        // bulk commands. Full email addresses are not written to the
        // command log either - the masked form plus the user id is
        // enough to identify a row.
        // subtoken-grace V1.0 (R-01): the ops bulk reset is always secure
        // mode — every user's grace prev is cleared in the same transaction,
        // zero grace, one audit event per user, no notification mail.
        $service = app(\App\Services\SubscriptionTokenService::class);
        // F-P-02-31: one user's failure must not abort the whole bulk
        // reset mid-way with no record of where it stopped. Isolate
        // each user, keep going, and finish with an explicit
        // succeeded/failed summary (failed users listed) plus a
        // FAILURE exit code when anything failed.
        $succeeded = 0;
        $failed = [];
        foreach (User::query()->lazyById(500) as $user)
        {
            try {
                $service->resetForBulk($user);
                $succeeded++;
                $this->info("已重置用户{$this->maskEmail((string) $user->email)}（id={$user->id}）的安全信息");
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

    private function maskEmail(string $email): string
    {
        $at = strpos($email, '@');
        if ($at === false || $at === 0) {
            return '***';
        }
        return $email[0] . '***' . substr($email, $at);
    }
}
