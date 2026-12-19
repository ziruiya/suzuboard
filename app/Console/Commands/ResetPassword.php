<?php

namespace App\Console\Commands;

use App\Services\AuthService;
use App\Utils\Helper;
use Illuminate\Console\Command;
use App\Models\User;

class ResetPassword extends Command
{
    protected $builder;
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reset:password {email} {password?}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '重置用户密码';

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
        $password = $this->argument('password') ;
        $user = User::byEmail($this->argument('email'))->first();
        if (!$user) abort(500, '邮箱不存在');
        $password = $password ?? Helper::guid(false);
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $saved = (new AuthService($user))->revokeAllSessionsAndBumpAuthVersion(
            fn (User $lockedUser) => $lockedUser->forceFill([
                'password' => $passwordHash,
                'password_algo' => null,
                'password_salt' => null,
            ])->save()
        );
        if (!$saved) abort(500, '重置失败');
        $this->info("!!!重置成功!!!");
        $this->info("新密码为：{$password}，请尽快修改密码。");
    }
}
