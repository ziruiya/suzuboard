<?php

namespace App\Console\Commands;

use App\Services\AuthService;
use App\Utils\Helper;
use Illuminate\Console\Command;
use App\Models\User;

class ResetPassword extends Command
{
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
    public function handle(): int
    {
        $password = $this->argument('password') ;
        $user = User::byEmail($this->argument('email'))->first();
        // F-P-02-28: console failures are command failures, not HTTP
        // 500s; scripted callers must be able to tell "no such user"
        // and "save failed" apart from a crash via the exit code.
        if (!$user) {
            $this->error('邮箱不存在');
            return self::FAILURE;
        }
        // F-P-02-27: the new password is never echoed back to the
        // terminal (terminal logs / scrollback / shoulder-surfing would
        // hand out a live credential). An operator-supplied password is
        // already known to the operator; an auto-generated one is
        // written once to a 0600 file (same pattern as
        // issue:node-credential) and only the path is printed.
        $provided = $password !== null;
        $password = $password ?? Helper::guid(false);
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $saved = (new AuthService($user))->revokeAllSessionsAndBumpAuthVersion(
            fn (User $lockedUser) => $lockedUser->forceFill([
                'password' => $passwordHash,
                'password_algo' => null,
                'password_salt' => null,
            ])->save()
        );
        if (!$saved) {
            $this->error('重置失败');
            return self::FAILURE;
        }
        $this->info("!!!重置成功!!!");
        if ($provided) {
            $this->info('密码已按命令行参数设置（终端不回显明文）。');
            return self::SUCCESS;
        }
        $dir = storage_path('app/password-resets');
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            $this->error('重置已生效，但一次性密码文件目录创建失败，请立即再次重置该用户密码。');
            return self::FAILURE;
        }
        $path = $dir . '/reset-' . $user->id . '-' . date('YmdHis') . '.txt';
        $fh = fopen($path, 'x');
        if ($fh === false || fwrite($fh, $password . "\n") === false) {
            if ($fh !== false) {
                fclose($fh);
            }
            $this->error('重置已生效，但一次性密码文件写入失败，请立即再次重置该用户密码。');
            return self::FAILURE;
        }
        fclose($fh);
        chmod($path, 0600);
        $this->info("新密码已写入一次性文件：{$path}（权限 0600，取用后请立即删除并尽快修改密码）");
        return self::SUCCESS;
    }
}
