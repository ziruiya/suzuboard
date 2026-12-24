<?php

namespace App\Console\Commands;

use App\Services\Plugin\PluginManager;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;
use function Laravel\Prompts\note;
use function Laravel\Prompts\select;

class XboardInstall extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'xboard:install';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'xboard 初始化安装';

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
        try {
            $isDocker = file_exists('/.dockerenv');
            // F-P-03-19: getenv returns strings, and any non-empty
            // string (including the literal "false") is truthy in
            // PHP — ENABLE_SQLITE=false used to FORCE sqlite. Parse
            // the flags as booleans: only 1/true/yes/on enable.
            $enableSqlite = $this->envFlag('ENABLE_SQLITE');
            $enableRedis = $this->envFlag('ENABLE_REDIS');
            $adminAccount = getenv('ADMIN_ACCOUNT', false);
            $this->info("__    __ ____                      _  ");
            $this->info("\ \  / /| __ )  ___   __ _ _ __ __| | ");
            $this->info(" \ \/ / | __ \ / _ \ / _` | '__/ _` | ");
            $this->info(" / /\ \ | |_) | (_) | (_| | | | (_| | ");
            $this->info("/_/  \_\|____/ \___/ \__,_|_|  \__,_| ");
            if (
                (File::exists(base_path() . '/.env') && filter_var($this->getEnvValue('INSTALLED'), FILTER_VALIDATE_BOOLEAN))
                || ($this->envFlag('INSTALLED') && $isDocker)
            ) {
                // already installed: nothing to do, not a failure
                // F-P-03-23: never fall back to the predictable
                // crc32b(app.key) derivation for the admin path; if no
                // secure_path is persisted yet, generate + persist a
                // random one (same FIX-P11 helper the install path uses).
                $securePath = admin_setting('secure_path', admin_setting('frontend_admin_path'));
                if (!is_string($securePath) || trim($securePath) === '') {
                    $securePath = \App\Support\AdminSecurePath::ensurePersisted();
                }
                $this->info("访问 http(s)://你的站点/{$securePath} 进入管理面板，你可以在用户中心修改你的密码。");
                $this->warn("如需重新安装请清空目录下 .env 文件的内容（Docker安装方式不可以删除此文件）");
                $this->warn("快捷清空.env命令：");
                note('rm .env && touch .env');
                return self::SUCCESS;
            }
            if (is_dir(base_path() . '/.env')) {
                $this->error('😔：安装失败，Docker环境下安装请保留空的 .env 文件');
                return self::FAILURE;
            }
            // 选择数据库类型
            $dbType = $enableSqlite ? 'sqlite' : select(
                label: '请选择数据库类型',
                options: [
                    'sqlite' => 'SQLite (无需额外安装)',
                    'mysql' => 'MySQL',
                    'postgresql' => 'PostgreSQL'
                ],
                default: 'sqlite'
            );

            // 使用 match 表达式配置数据库
            $envConfig = match ($dbType) {
                'sqlite' => $this->configureSqlite(),
                'mysql' => $this->configureMysql(),
                'postgresql' => $this->configurePostgresql(),
                default => throw new \InvalidArgumentException("不支持的数据库类型: {$dbType}")
            };

            if (is_null($envConfig)) {
                return self::FAILURE; // 用户选择退出安装 / 数据库配置失败
            }
            $envConfig['APP_KEY'] = 'base64:' . base64_encode(Encrypter::generateKey('AES-256-CBC'));
            $isReidsValid = false;
            while (!$isReidsValid) {
                // 判断是否为Docker环境
                $useBuiltinRedis = $isDocker && ($enableRedis || confirm(label: '是否启用Docker内置的Redis', default: true, yes: '启用', no: '不启用'));
                if ($useBuiltinRedis) {
                    $envConfig['REDIS_HOST'] = '/data/redis.sock';
                    $envConfig['REDIS_PORT'] = 0;
                    $envConfig['REDIS_PASSWORD'] = null;
                    $isReidsValid = true;
                    break;
                }
                $envConfig['REDIS_HOST'] = text(label: '请输入Redis地址', default: '127.0.0.1', required: true);
                $envConfig['REDIS_PORT'] = text(label: '请输入Redis端口', default: '6379', required: true);
                $envConfig['REDIS_PASSWORD'] = password(label: '请输入redis密码(默认: null)');
                $redisConfig = [
                    'client' => 'phpredis',
                    'default' => [
                        'host' => $envConfig['REDIS_HOST'],
                        'password' => $envConfig['REDIS_PASSWORD'],
                        'port' => $envConfig['REDIS_PORT'],
                        'database' => 0,
                    ],
                ];
                try {
                    $redis = new \Illuminate\Redis\RedisManager(app(), 'phpredis', $redisConfig);
                    $redis->ping();
                    $isReidsValid = true;
                } catch (\Exception $e) {
                    // 连接失败，输出错误消息
                    $this->error("redis连接失败：" . $e->getMessage());
                    $this->info("请重新输入REDIS配置");
                    $enableRedis = false;
                    sleep(1);
                }
            }

            // F-P-03-20: reaching here with a non-empty .env means the
            // file carries real configuration but no truthy INSTALLED
            // marker — overwriting it wholesale would silently destroy
            // existing DB/Redis credentials. Back it up first; if the
            // backup fails, abort instead of destroying it.
            if (!$this->backupExistingEnvFile()) {
                return self::FAILURE;
            }
            if (!copy(base_path() . '/.env.example', base_path() . '/.env')) {
                abort(500, '复制环境文件失败，请检查目录权限');
            }
            ;
            $email = !empty($adminAccount) ? $adminAccount : text(
                label: '请输入管理员账号',
                required: true,
                validate: fn(string $email): ?string => match (true) {
                    !filter_var($email, FILTER_VALIDATE_EMAIL) => '请输入有效的邮箱地址.',
                    default => null,
                }
            );
            $password = Helper::guid(false);
            if (!$this->saveToEnv($envConfig)) {
                $this->error('写入 .env 失败，安装中止。');
                return self::FAILURE;
            }

            $installDriverOverrides = [
                'CACHE_DRIVER' => 'array',
                'QUEUE_CONNECTION' => 'sync',
                'SESSION_DRIVER' => 'array',
            ];
            foreach ($installDriverOverrides as $key => $value) {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
            Config::set('cache.default', 'array');
            Config::set('queue.default', 'sync');
            Config::set('session.driver', 'array');

            if ($this->call('config:cache') !== 0) {
                $this->error('config:cache 失败，安装中止。');
                return self::FAILURE;
            }
            Artisan::call('cache:clear');
            $this->info('正在导入数据库请稍等...');
            // D-P1-07: verify the migration result; never continue on failure.
            $migrateCode = Artisan::call("migrate", ['--force' => true]);
            $this->info(Artisan::output());
            if ($migrateCode !== 0) {
                $this->error("数据库迁移失败（退出码 {$migrateCode}），安装中止。");
                return self::FAILURE;
            }
            if (!Schema::hasTable('migrations') || !Schema::hasTable('v2_user')) {
                $this->error('迁移后 schema 读回失败（migrations / v2_user 缺失），安装中止。');
                return self::FAILURE;
            }
            $this->info('数据库导入完成');
            $this->info('开始注册管理员账号');
            if (!self::registerAdmin($email, $password)) {
                abort(500, '管理员账号注册失败，请重试');
            }
            $this->info('正在安装默认插件...');
            try {
                PluginManager::installDefaultPlugins();
            } catch (\Throwable $e) {
                $this->error('默认插件安装失败：' . $e->getMessage());
                return self::FAILURE;
            }
            $this->info('默认插件安装完成');

            // D-P1-07 smoke check: the admin account must read back from the
            // database before the install may be marked as installed.
            if (!User::where('email', $email)->where('is_admin', 1)->exists()) {
                $this->error('管理员账号读回失败，安装中止（未写入 INSTALLED）。');
                return self::FAILURE;
            }

            $this->info('🎉：一切就绪');
            $this->info("管理员邮箱：{$email}");
            $this->info("管理员密码：{$password}");

            // FIX-P11 (F-P-03-8): persist a random high-entropy secure
            // path instead of relying on the 32-bit crc32b(app.key)
            // fallback derivation.
            $defaultSecurePath = \App\Support\AdminSecurePath::ensurePersisted();
            $this->info("访问 http(s)://你的站点/{$defaultSecurePath} 进入管理面板，你可以在用户中心修改你的密码。");
            // INSTALLED=true is written only after migrate + admin + plugins
            // + schema smoke checks above have all passed, and the write
            // itself is verified by reading the value back.
            $envConfig['INSTALLED'] = true;
            if (!$this->saveToEnv($envConfig)) {
                $this->error('写入 INSTALLED 标记失败，安装未完成。');
                return self::FAILURE;
            }
            if (!(bool) $this->getEnvValue('INSTALLED')) {
                $this->error('INSTALLED 标记读回失败，安装未完成。');
                return self::FAILURE;
            }
            foreach (array_keys($installDriverOverrides) as $key) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            }
            Artisan::call('config:clear');
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }

    public static function registerAdmin($email, $password)
    {
        $user = new User();
        $user->email = $email;
        if (strlen($password) < 8) {
            abort(500, '管理员密码长度最小为8位字符');
        }
        $user->password = password_hash($password, PASSWORD_DEFAULT);
        $user->uuid = Helper::guid(true);
        $user->token = Helper::guid();
        $user->is_admin = 1;
        return $user->save();
    }

    /**
     * F-P-03-20: if an .env file with real content already exists,
     * copy it to a timestamped .bak-<YmdHis> sibling before the
     * install overwrites it. Returns false (after printing the
     * reason) when the backup cannot be made — the caller aborts
     * rather than destroying the existing configuration. An absent
     * or empty .env (the Docker install keeps an empty one) needs
     * no backup and returns true.
     */
    private function backupExistingEnvFile(): bool
    {
        $existingEnv = app()->environmentFilePath();
        if (!File::exists($existingEnv) || trim((string) File::get($existingEnv)) === '') {
            return true;
        }
        $backupEnv = $existingEnv . '.bak-' . date('YmdHis');
        if (!copy($existingEnv, $backupEnv)) {
            $this->error('既有 .env 备份失败，安装中止（未覆盖原文件）。');
            return false;
        }
        $this->warn("既有 .env 已备份到：{$backupEnv}");
        return true;
    }

    /**
     * F-P-03-19 helper: parse a process env flag as a boolean.
     * Only 1/true/yes/on (any case) count as enabled; "false"/"0"/""
     * and unset all count as disabled.
     */
    private function envFlag(string $name): bool
    {
        $value = getenv($name);
        return $value !== false && filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function set_env_var($key, $value)
    {
        // F-P-03-21: serialise the value safely for a .env line. The
        // old "quote only if it contains a space" rule let a value
        // containing a newline inject arbitrary new config lines
        // (including overwriting APP_KEY/INSTALLED), let embedded
        // double quotes break the quoting structure, and missed
        // values that START with a space (strpos === 0 is falsy).
        // Newlines can never be represented on one .env line: refuse
        // the write (saveToEnv propagates the failure and the caller
        // aborts the install) instead of writing a corrupt file.
        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        }
        $value = (string) ($value ?? '');
        if (strpbrk($value, "\r\n") !== false) {
            return false;
        }
        if ($value !== '' && !preg_match('/^[A-Za-z0-9_\.\-:\/@%+=,]+$/', $value)) {
            $value = '"' . str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value) . '"';
        }
        $key = strtoupper($key);

        $envPath = app()->environmentFilePath();
        $contents = file_get_contents($envPath);

        if (preg_match("/^{$key}=[^\r\n]*/m", $contents, $matches)) {
            $contents = str_replace($matches[0], "{$key}={$value}", $contents);
        } else {
            $contents .= "\n{$key}={$value}\n";
        }

        return file_put_contents($envPath, $contents) !== false;
    }

    private function saveToEnv($data = [])
    {
        $ok = true;
        foreach ($data as $key => $value) {
            if (!self::set_env_var($key, $value)) {
                $ok = false;
            }
        }
        return $ok;
    }

    function getEnvValue($key, $default = null)
    {
        $dotenv = \Dotenv\Dotenv::createImmutable(base_path());
        $dotenv->load();

        return Env::get($key, $default);
    }

    /**
     * 配置 SQLite 数据库
     *
     * @return array|null
     */
    private function configureSqlite(): ?array
    {
        $sqliteFile = '.docker/.data/database.sqlite';
        if (!file_exists(base_path($sqliteFile))) {
            // 创建空文件
            if (!touch(base_path($sqliteFile))) {
                $this->error("sqlite创建失败: $sqliteFile");
                return null;
            }
        }

        $envConfig = [
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $sqliteFile,
            'DB_HOST' => '',
            'DB_USERNAME' => '',
            'DB_PASSWORD' => '',
        ];

        try {
            Config::set("database.default", 'sqlite');
            Config::set("database.connections.sqlite.database", base_path($envConfig['DB_DATABASE']));
            DB::purge('sqlite');
            DB::connection('sqlite')->getPdo();

            if (!blank(DB::connection('sqlite')->getPdo()->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(\PDO::FETCH_COLUMN))) {
                if (confirm(label: '检测到数据库中已经存在数据，是否要清空数据库以便安装新的数据？', default: false, yes: '清空', no: '退出安装')) {
                    $this->info('正在清空数据库请稍等');
                    $this->call('db:wipe', ['--force' => true]);
                    $this->info('数据库清空完成');
                } else {
                    return null;
                }
            }
        } catch (\Exception $e) {
            $this->error("SQLite数据库连接失败：" . $e->getMessage());
            return null;
        }

        return $envConfig;
    }

    /**
     * 配置 MySQL 数据库
     *
     * @return array
     */
    private function configureMysql(): ?array
    {
        $attempts = 0;
        while (true) {
            $envConfig = [
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => text(label: "请输入MySQL数据库地址", default: '127.0.0.1', required: true),
                'DB_PORT' => text(label: '请输入MySQL数据库端口', default: '3306', required: true),
                'DB_DATABASE' => text(label: '请输入MySQL数据库名', default: 'xboard', required: true),
                'DB_USERNAME' => text(label: '请输入MySQL数据库用户名', default: 'root', required: true),
                'DB_PASSWORD' => password(label: '请输入MySQL数据库密码'),
            ];

            try {
                Config::set("database.default", 'mysql');
                Config::set("database.connections.mysql.host", $envConfig['DB_HOST']);
                Config::set("database.connections.mysql.port", $envConfig['DB_PORT']);
                Config::set("database.connections.mysql.database", $envConfig['DB_DATABASE']);
                Config::set("database.connections.mysql.username", $envConfig['DB_USERNAME']);
                Config::set("database.connections.mysql.password", $envConfig['DB_PASSWORD']);
                DB::purge('mysql');
                DB::connection('mysql')->getPdo();

                if (!blank(DB::connection('mysql')->select('SHOW TABLES'))) {
                    if (confirm(label: '检测到数据库中已经存在数据，是否要清空数据库以便安装新的数据？', default: false, yes: '清空', no: '退出安装')) {
                        $this->info('正在清空数据库请稍等');
                        $this->call('db:wipe', ['--force' => true]);
                        $this->info('数据库清空完成');
                        return $envConfig;
                    } else {
                        return null; // 不清空即退出安装（与 SQLite 路径口径一致）
                    }
                }

                return $envConfig;
            } catch (\Exception $e) {
                $this->error("MySQL数据库连接失败：" . $e->getMessage());
                if (++$attempts >= 3) {
                    $this->error('MySQL数据库连接多次失败，退出安装。');
                    return null;
                }
                $this->info("请重新输入MySQL数据库配置");
            }
        }
    }

    /**
     * 配置 PostgreSQL 数据库
     *
     * @return array
     */
    private function configurePostgresql(): ?array
    {
        $attempts = 0;
        while (true) {
            $envConfig = [
                'DB_CONNECTION' => 'pgsql',
                'DB_HOST' => text(label: "请输入PostgreSQL数据库地址", default: '127.0.0.1', required: true),
                'DB_PORT' => text(label: '请输入PostgreSQL数据库端口', default: '5432', required: true),
                'DB_DATABASE' => text(label: '请输入PostgreSQL数据库名', default: 'xboard', required: true),
                'DB_USERNAME' => text(label: '请输入PostgreSQL数据库用户名', default: 'postgres', required: true),
                'DB_PASSWORD' => password(label: '请输入PostgreSQL数据库密码'),
            ];

            try {
                Config::set("database.default", 'pgsql');
                Config::set("database.connections.pgsql.host", $envConfig['DB_HOST']);
                Config::set("database.connections.pgsql.port", $envConfig['DB_PORT']);
                Config::set("database.connections.pgsql.database", $envConfig['DB_DATABASE']);
                Config::set("database.connections.pgsql.username", $envConfig['DB_USERNAME']);
                Config::set("database.connections.pgsql.password", $envConfig['DB_PASSWORD']);
                DB::purge('pgsql');
                DB::connection('pgsql')->getPdo();

                // 检查PostgreSQL数据库是否有表
                $tables = DB::connection('pgsql')->select("SELECT tablename FROM pg_tables WHERE schemaname = 'public'");
                if (!blank($tables)) {
                    if (confirm(label: '检测到数据库中已经存在数据，是否要清空数据库以便安装新的数据？', default: false, yes: '清空', no: '退出安装')) {
                        $this->info('正在清空数据库请稍等');
                        $this->call('db:wipe', ['--force' => true]);
                        $this->info('数据库清空完成');
                        return $envConfig;
                    } else {
                        return null; // 不清空即退出安装（与 SQLite 路径口径一致）
                    }
                }

                return $envConfig;
            } catch (\Exception $e) {
                $this->error("PostgreSQL数据库连接失败：" . $e->getMessage());
                if (++$attempts >= 3) {
                    $this->error('PostgreSQL数据库连接多次失败，退出安装。');
                    return null;
                }
                $this->info("请重新输入PostgreSQL数据库配置");
            }
        }
    }
}
