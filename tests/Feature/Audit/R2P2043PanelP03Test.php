<?php

namespace Tests\Feature\Audit;

use App\Console\Commands\XboardInstall;
use App\Console\Kernel as ConsoleKernel;
use App\Exceptions\Handler;
use App\Helpers\ApiResponse;
use App\Helpers\ResponseEnum;
use App\Http\Controllers\V1\Client\AppController;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ShardFulfillmentException;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\Plugin\PluginManager;
use App\Services\ServerKeyResolver;
use App\Services\TrafficBatchGuard;
use Dotenv\Dotenv;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * fix-round2 R2-P2-043 (panel singles P-03, 13 P2):
 * F-P-03-01 / 05 / 15 / 17 / 19 / 20 / 21 / 23 / 35 / 41 / 44 / 46 / 53.
 */
class R2P2043PanelP03Test extends TestCase
{
    use RefreshDatabase;

    private function responder(): object
    {
        return new class {
            use ApiResponse;
        };
    }

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    private function makeUser(array $attrs = []): User
    {
        return User::forceCreate($attrs + [
            'email' => Str::uuid() . '@example.test',
            'password' => bcrypt('test-password'),
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
            'expired_at' => time() + 86400,
            'banned' => 0,
        ]);
    }

    // ---------------------------------------------------------------
    // F-P-03-01: shard:inspect must scan the whole stuck backlog
    // ---------------------------------------------------------------

    public function test_shard_inspect_scans_beyond_the_first_500_stuck_orders(): void
    {
        Plan::forceCreate([
            'id' => 3, 'group_id' => 1, 'transfer_enable' => 200, 'name' => 'p043-plan',
            'show' => 1, 'sort' => 0, 'renew' => 1, 'sell' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 29],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY, 'capacity_limit' => null,
        ]);
        DB::table('v2_settings')->where('name', 'shard_activation_state')->update(['value' => 'activated']);
        DB::table('v2_settings')->where('name', 'shard_autosign_enabled')->update(['value' => '0']);
        $user = $this->makeUser(['plan_id' => 3]);

        $rows = [];
        for ($i = 0; $i < 505; $i++) {
            $rows[] = [
                'user_id' => $user->id, 'plan_id' => 3, 'period' => Plan::PERIOD_MONTHLY,
                'trade_no' => 'p043' . Str::random(14) . $i, 'total_amount' => 2900,
                'status' => Order::STATUS_PROCESSING, 'type' => Order::TYPE_NEW_PURCHASE,
                'paid_at' => time() - 60, 'created_at' => time(), 'updated_at' => time(),
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('v2_order')->insert($chunk);
        }

        Artisan::call('shard:inspect');
        $this->assertStringContainsString('D_paid_unopened_orders=505', Artisan::output());
        $this->assertSame(505, ShardFulfillmentException::count(),
            'orders past the old 500-row scan cap must still get their INV-11 exception rows');
    }

    // ---------------------------------------------------------------
    // F-P-03-05: ss2022 2->3 needs its own attestation + dwell proof
    // ---------------------------------------------------------------

    private function makeLegacyNode(): Server
    {
        $server = Server::create([
            'name' => 'ss-node-043', 'type' => Server::TYPE_SHADOWSOCKS,
            'host' => '127.0.0.1', 'port' => 443, 'server_port' => 443,
            'rate' => '1', 'group_id' => [1], 'enabled' => true,
            'protocol_settings' => ['cipher' => '2022-blake3-aes-256-gcm'],
        ]);
        $server->forceFill([
            'ss2022_key' => null,
            'ss2022_key_stage' => ServerKeyResolver::STAGE_UNSTAGED,
            'created_at' => '2026-01-02 03:04:05',
        ])->saveQuietly();
        return $server->refresh();
    }

    public function test_advance_2_to_3_requires_refresh_cycle_flag_and_verifiable_dwell(): void
    {
        $node = $this->makeLegacyNode();
        Artisan::call('ss2022:backfill-keys');
        $this->assertSame(0, Artisan::call('ss2022:advance-key', [
            'server' => $node->id, '--confirm-dual-verified' => true,
        ]));
        $node = $node->refresh();
        $this->assertSame(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED, ServerKeyResolver::stage($node));
        $this->assertNotEmpty($node->getAttribute('ss2022_stage2_at'), 'the 1->2 flip must record when stage 2 began');

        // No attestation: refused, nothing moves.
        $this->assertNotSame(0, Artisan::call('ss2022:advance-key', ['server' => $node->id]));
        $this->assertStringContainsString('--confirm-refresh-cycle-elapsed', Artisan::output());
        $this->assertSame(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED, ServerKeyResolver::stage($node->refresh()));

        // Attestation but stage 2 is only seconds old: still refused.
        $this->assertNotSame(0, Artisan::call('ss2022:advance-key', [
            'server' => $node->id, '--confirm-refresh-cycle-elapsed' => true,
        ]));
        $this->assertSame(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED, ServerKeyResolver::stage($node->refresh()));

        // Attestation + a full refresh cycle verifiably spent in stage 2: closes.
        $node->forceFill(['ss2022_stage2_at' => time() - 90000])->saveQuietly();
        $this->assertSame(0, Artisan::call('ss2022:advance-key', [
            'server' => $node->id, '--confirm-refresh-cycle-elapsed' => true,
        ]));
        $this->assertSame(ServerKeyResolver::STAGE_CLOSED, ServerKeyResolver::stage($node->refresh()));
    }

    // ---------------------------------------------------------------
    // F-P-03-15: ticket:tg-reply replier must be an enabled admin;
    // closed tickets are refused
    // ---------------------------------------------------------------

    private function makeTicket(int $userId, int $status): int
    {
        return (int) DB::table('v2_ticket')->insertGetId([
            'user_id' => $userId, 'subject' => 'help', 'level' => 1,
            'status' => $status, 'reply_status' => 0,
            'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    public function test_tg_reply_skips_banned_admin_and_refuses_closed_ticket(): void
    {
        $bannedAdmin = $this->makeUser(['is_admin' => 1, 'banned' => 1]);
        $enabledAdmin = $this->makeUser(['is_admin' => 1, 'banned' => 0]);
        $this->assertLessThan($enabledAdmin->id, $bannedAdmin->id);
        $owner = $this->makeUser();

        $open = $this->makeTicket($owner->id, Ticket::STATUS_OPENING);
        $code = Artisan::call('ticket:tg-reply', [
            'ticket' => $open, 'payload' => base64_encode('bridge reply'),
        ]);
        $this->assertSame(0, $code);
        $message = TicketMessage::where('ticket_id', $open)->latest('id')->first();
        $this->assertNotNull($message);
        $this->assertSame((int) $enabledAdmin->id, (int) $message->user_id,
            'the reply must be attributed to the first ENABLED admin, not the banned first admin');

        $closed = $this->makeTicket($owner->id, Ticket::STATUS_CLOSED);
        $before = TicketMessage::where('ticket_id', $closed)->count();
        $code = Artisan::call('ticket:tg-reply', [
            'ticket' => $closed, 'payload' => base64_encode('too late'),
        ]);
        $this->assertSame(1, $code);
        $this->assertSame($before, TicketMessage::where('ticket_id', $closed)->count());
    }

    public function test_tg_reply_fails_when_only_banned_admin_exists(): void
    {
        $this->makeUser(['is_admin' => 1, 'banned' => 1]);
        $owner = $this->makeUser();
        $ticket = $this->makeTicket($owner->id, Ticket::STATUS_OPENING);
        $code = Artisan::call('ticket:tg-reply', [
            'ticket' => $ticket, 'payload' => base64_encode('hello'),
        ]);
        $this->assertSame(1, $code);
        $this->assertSame(0, TicketMessage::where('ticket_id', $ticket)->count());
    }

    // ---------------------------------------------------------------
    // F-P-03-17: historical unrecoverable rows must not fail reconcile
    // ---------------------------------------------------------------

    public function test_traffic_reconcile_succeeds_with_only_historical_unrecoverable_rows(): void
    {
        DB::table('suzu_traffic_batches')->insert([
            'batch_hash' => 'p043-historical-unrecoverable',
            'server_id' => 1,
            'processor' => TrafficBatchGuard::PROCESSOR_INBOX,
            'content_hash' => 'p043',
            'payload' => '{}',
            'status' => TrafficBatchGuard::STATUS_UNRECOVERABLE,
            'created_at' => time() - 86400,
        ]);
        $code = Artisan::call('suzu:traffic-batch-reconcile', ['--older-than' => 0]);
        $this->assertSame(0, $code, 'a long-disposed historical unrecoverable batch must not fail every later run');
        $this->assertStringContainsString('"unrecoverable":1', Artisan::output());
    }

    // ---------------------------------------------------------------
    // F-P-03-19/20/21/23: XboardInstall
    // ---------------------------------------------------------------

    private function installCommand(): XboardInstall
    {
        $cmd = new XboardInstall();
        $cmd->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput()));
        return $cmd;
    }

    private function callInstallPrivate(XboardInstall $cmd, string $method, array $args = []): mixed
    {
        $m = new \ReflectionMethod($cmd, $method);
        $m->setAccessible(true);
        return $m->invokeArgs($cmd, $args);
    }

    public function test_install_env_flags_parse_boolean_strings(): void
    {
        $cmd = $this->installCommand();
        try {
            putenv('ENABLE_SQLITE=false');
            $this->assertFalse($this->callInstallPrivate($cmd, 'envFlag', ['ENABLE_SQLITE']));
            putenv('ENABLE_SQLITE=0');
            $this->assertFalse($this->callInstallPrivate($cmd, 'envFlag', ['ENABLE_SQLITE']));
            putenv('ENABLE_SQLITE=true');
            $this->assertTrue($this->callInstallPrivate($cmd, 'envFlag', ['ENABLE_SQLITE']));
            putenv('ENABLE_SQLITE');
            $this->assertFalse($this->callInstallPrivate($cmd, 'envFlag', ['ENABLE_SQLITE']));
        } finally {
            putenv('ENABLE_SQLITE');
        }
    }

    public function test_install_backs_up_existing_env_before_overwrite(): void
    {
        $dir = sys_get_temp_dir() . '/p043-env-' . Str::random(8);
        mkdir($dir);
        file_put_contents($dir . '/.env.p043', "DB_PASSWORD=keep-me\n");
        app()->useEnvironmentPath($dir);
        app()->loadEnvironmentFrom('.env.p043');
        try {
            $this->assertTrue($this->callInstallPrivate($this->installCommand(), 'backupExistingEnvFile'));
            $backups = glob($dir . '/.env.p043.bak-*') ?: [];
            $this->assertCount(1, $backups, 'a non-empty pre-existing .env must be backed up before overwrite');
            $this->assertStringContainsString('keep-me', (string) file_get_contents($backups[0]));
            $this->assertStringContainsString('keep-me', (string) file_get_contents($dir . '/.env.p043'),
                'the backup step itself must not modify the original');
        } finally {
            app()->useEnvironmentPath(base_path());
            app()->loadEnvironmentFrom('.env');
            foreach (scandir($dir) ?: [] as $f) {
                if ($f !== '.' && $f !== '..') {
                    unlink($dir . '/' . $f);
                }
            }
            rmdir($dir);
        }
    }

    public function test_install_set_env_var_escapes_values_and_refuses_newlines(): void
    {
        $dir = sys_get_temp_dir() . '/p043-env-' . Str::random(8);
        mkdir($dir);
        file_put_contents($dir . '/.env.p043', "APP_KEY=old\n");
        app()->useEnvironmentPath($dir);
        app()->loadEnvironmentFrom('.env.p043');
        $cmd = $this->installCommand();
        try {
            // Newline injection: refused, file untouched.
            $this->assertFalse($this->callInstallPrivate($cmd, 'set_env_var', ['DB_PASSWORD', "x\nAPP_KEY=pwned"]));
            $this->assertSame("APP_KEY=old\n", (string) file_get_contents($dir . '/.env.p043'));

            // Quotes / spaces / # / leading space: quoted + escaped, round-trips exactly.
            $nasty = ' p@ss "word" #1';
            $this->assertTrue($this->callInstallPrivate($cmd, 'set_env_var', ['DB_PASSWORD', $nasty]));
            $contents = (string) file_get_contents($dir . '/.env.p043');
            $this->assertSame(1, substr_count($contents, 'DB_PASSWORD='));
            $parsed = Dotenv::parse($contents);
            $this->assertSame($nasty, $parsed['DB_PASSWORD']);
            $this->assertSame('old', $parsed['APP_KEY']);
        } finally {
            app()->useEnvironmentPath(base_path());
            app()->loadEnvironmentFrom('.env');
            foreach (scandir($dir) ?: [] as $f) {
                if ($f !== '.' && $f !== '..') {
                    unlink($dir . '/' . $f);
                }
            }
            rmdir($dir);
        }
    }

    public function test_install_installed_branch_has_no_crc32b_secure_path_fallback(): void
    {
        $source = (string) file_get_contents(app_path('Console/Commands/XboardInstall.php'));
        $this->assertStringNotContainsString("hash('crc32b'", $source,
            'the predictable crc32b(app.key) admin-path fallback must be gone from the installed branch');
        // The replacement persists a random path and reuses it.
        $path = \App\Support\AdminSecurePath::ensurePersisted();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $path);
        $this->assertNotSame(hash('crc32b', (string) config('app.key')), $path);
        $this->assertSame($path, \App\Support\AdminSecurePath::ensurePersisted());
    }

    // ---------------------------------------------------------------
    // F-P-03-35: plugin initialisation failure must be logged
    // ---------------------------------------------------------------

    public function test_plugin_initialisation_failure_is_logged_not_swallowed(): void
    {
        $throwing = new class extends PluginManager {
            public function initializeEnabledPlugins(): void
            {
                throw new \RuntimeException('boom-043');
            }
        };
        app()->instance(PluginManager::class, $throwing);
        Log::spy();

        $kernel = app(ConsoleKernel::class);
        $m = new \ReflectionMethod($kernel, 'commands');
        $m->setAccessible(true);
        $m->invoke($kernel);

        Log::shouldHaveReceived('error')
            ->with('plugin.initialise_failed', \Mockery::on(
                fn ($ctx) => ($ctx['message'] ?? null) === 'boom-043'
            ))
            ->once();
    }

    // ---------------------------------------------------------------
    // F-P-03-41: server-settings QueryException must be fully reported
    // ---------------------------------------------------------------

    public function test_handler_reports_server_settings_query_exception_with_context(): void
    {
        Log::spy();
        $exception = new QueryException(
            'mysql',
            'select protocol_settings from v2_server where id = ?',
            [1],
            new \Exception('db boom 043')
        );
        $handler = new Handler(app());
        $handler->report($exception);

        Log::shouldHaveReceived('error')
            ->with('Server protocol settings database query failed', \Mockery::on(
                fn ($ctx) => str_contains((string) ($ctx['sql'] ?? ''), 'v2_server')
                    && str_contains((string) ($ctx['message'] ?? ''), 'db boom 043')
            ))
            ->once();
    }

    // ---------------------------------------------------------------
    // F-P-03-44: fail() must never answer a success-class HTTP status
    // ---------------------------------------------------------------

    public function test_fail_responses_never_use_success_http_status(): void
    {
        $default = $this->responder()->fail();
        $this->assertSame('fail', $default->getData(true)['status']);
        $this->assertGreaterThanOrEqual(400, $default->getStatusCode(),
            'the default failure code [200002] must not answer HTTP 200');

        $registered = $this->responder()->fail(ResponseEnum::USER_ACCOUNT_REGISTERED);
        $this->assertNotSame(230, $registered->getStatusCode());
        $this->assertGreaterThanOrEqual(400, $registered->getStatusCode());

        $notFound = $this->responder()->fail(ResponseEnum::CLIENT_NOT_FOUND_ERROR);
        $this->assertSame(404, $notFound->getStatusCode(), 'valid HTTP prefixes keep their status');

        $ok = $this->responder()->success(['x' => 1]);
        $this->assertSame(200, $ok->getStatusCode(), 'success path is unchanged');
    }

    // ---------------------------------------------------------------
    // F-P-03-46: source_base_url must not trust a foreign Referer
    // ---------------------------------------------------------------

    public function test_source_base_url_ignores_cross_origin_referer(): void
    {
        $foreign = Request::create('https://panel.example.com/api/v1/user/order/checkout', 'POST', [], [], [], [
            'HTTP_REFERER' => 'https://evil.example.net/phish',
            'HTTP_HOST' => 'panel.example.com', 'HTTPS' => 'on',
        ]);
        $this->app->instance('request', $foreign);
        $this->assertSame('https://panel.example.com/', source_base_url(''));

        $schemePoison = Request::create('https://panel.example.com/x', 'POST', [], [], [], [
            'HTTP_REFERER' => 'javascript://panel.example.com/%0aalert(1)',
            'HTTP_HOST' => 'panel.example.com', 'HTTPS' => 'on',
        ]);
        $this->app->instance('request', $schemePoison);
        $this->assertSame('https://panel.example.com/', source_base_url(''));

        // Same-origin Referer (the distribution-name checkout flow) still wins.
        $sameOrigin = Request::create('https://dist.example.com/api/v1/user/order/checkout', 'POST', [], [], [], [
            'HTTP_REFERER' => 'https://dist.example.com/',
            'HTTP_HOST' => 'dist.example.com', 'HTTPS' => 'on',
        ]);
        $this->app->instance('request', $sameOrigin);
        $this->assertSame('https://dist.example.com/', source_base_url(''));
    }

    // ---------------------------------------------------------------
    // F-P-03-53: getConfig must survive a structurally incomplete template
    // ---------------------------------------------------------------

    public function test_get_config_survives_structurally_incomplete_custom_template(): void
    {
        $custom = base_path('resources/rules/custom.app.clash.yaml');
        $this->assertFalse(file_exists($custom), 'precondition: no custom template in the test tree');
        file_put_contents($custom, "mixed-port: 7890\nproxy-groups:\n  - { name: \"G1\", type: select }\n  - \"garbage\"\n");
        try {
            $user = $this->makeUser();
            $request = Request::create('/api/v1/client/app/getConfig', 'GET');
            $request->setUserResolver(fn () => $user);
            $out = (new AppController())->getConfig($request);
            $this->assertIsString($out);
            $parsed = Yaml::parse($out);
            $this->assertSame([], $parsed['proxies'], 'a missing proxies key defaults to an empty list');
            $this->assertCount(1, $parsed['proxy-groups'], 'malformed groups are dropped, well-formed ones kept');
            $this->assertSame([], $parsed['proxy-groups'][0]['proxies']);
        } finally {
            unlink($custom);
        }
    }
}
