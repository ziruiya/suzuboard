<?php

namespace Tests\Feature\Audit;

use App\Models\User;
use App\Services\ApiContractRegistry;
use App\Services\AppRateLimitService;
use App\Services\Archive\SafeZipExtractor;
use App\Services\Auth\LoginService;
use App\Services\Auth\MailLinkService;
use App\Services\AuthService;
use App\Services\Autoheal\DnsAuthoritative;
use App\Services\Autoheal\HealthIngest;
use App\Services\Autoheal\JudgementEngine;
use App\Support\Setting;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use ZipArchive;

class P15FilterModel extends Model
{
    use \App\Scope\FilterScope;

    protected $table = 'p15_filter_items';
    public $timestamps = false;
    protected $guarded = [];
}

class P15FixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
    }

    private function createUser(string $email, string $password): User
    {
        return User::forceCreate([
            'email' => $email,
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(true),
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    // F-P-15-09 / 10: LIKE wildcards in the value are literal; `in` needs an array.
    public function test_filter_scope_like_escapes_wildcards_and_in_requires_array(): void
    {
        Schema::create('p15_filter_items', function (Blueprint $t) {
            $t->increments('id');
            $t->string('name');
        });
        P15FilterModel::insert([
            ['name' => '100% sure'],
            ['name' => '1000 sure'],
            ['name' => 'a_b'],
            ['name' => 'axb'],
        ]);
        $run = function (array $filter) {
            $request = Request::create('/x', 'GET', ['filter' => [$filter]]);
            $this->app->instance('request', $request);
            return P15FilterModel::query()->setFilterAllowKeys('name')->pluck('name')->all();
        };
        $this->assertSame(['100% sure'], $run(['key' => 'name', 'condition' => 'like', 'value' => '100%']));
        $this->assertSame(['a_b'], $run(['key' => 'name', 'condition' => 'like', 'value' => 'a_b']));
        $this->assertSame(['100% sure', '1000 sure'], $run(['key' => 'name', 'condition' => 'in', 'value' => ['100% sure', '1000 sure']]));
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $run(['key' => 'name', 'condition' => 'in', 'value' => '100% sure']);
    }

    // F-P-15-11
    public function test_api_contract_registry_tolerates_missing_config_and_keys(): void
    {
        config()->set('api-contracts', null);
        $registry = new ApiContractRegistry();
        $this->assertSame([], $registry->all());
        $this->assertSame([], $registry->sensitive());
        config()->set('api-contracts', [
            'a' => ['name' => 'a'],
            'b' => ['name' => 'b', 'field_policy' => 'full'],
        ]);
        $this->assertSame(['b'], array_keys($registry->sensitive()));
    }

    // F-P-15-12: a failed reserve rolls back earlier increments.
    public function test_reserve_rolls_back_on_partial_increment_failure(): void
    {
        // R6/F11: bucket names are registry vocabulary, not test-local
        // inventions - the merged CacheKey registry (078) throws on
        // unregistered keys, so this case borrows two registered
        // rate-limit buckets as its good/bad pair (the Cache facade is
        // fully mocked; the buckets are opaque identities here).
        $good = CacheKey::get('COUPON_CHECK_USER_RATE_LIMIT', 'x');
        $bad = CacheKey::get('INVITE_PV_IP_RATE_LIMIT', 'x');
        $store = [];
        $lock = \Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $lock->shouldReceive('block')->andReturnUsing(fn ($secs, $cb) => $cb());
        Cache::shouldReceive('lock')->andReturn($lock);
        Cache::shouldReceive('get')->andReturnUsing(function ($k, $d = null) use (&$store) { return $store[$k] ?? $d; });
        Cache::shouldReceive('add')->andReturnUsing(function ($k, $v) use (&$store) { if (!isset($store[$k])) { $store[$k] = $v; } return true; });
        Cache::shouldReceive('increment')->andReturnUsing(function ($k) use (&$store, $bad) {
            if ($k === $bad) { return false; }
            $store[$k] = (int) ($store[$k] ?? 0) + 1; return $store[$k];
        });
        Cache::shouldReceive('decrement')->andReturnUsing(function ($k) use (&$store) { $store[$k] = (int) ($store[$k] ?? 0) - 1; return $store[$k]; });
        $service = app(AppRateLimitService::class);
        $this->assertFalse($service->reserve('p15-rollback', [$good => 5, $bad => 5], 60));
        $this->assertSame(0, (int) ($store[$good] ?? 0));
    }

    // F-P-15-13: lock timeout is distinguishable from a real zero count.
    public function test_hit_returns_minus_one_on_lock_timeout(): void
    {
        $lock = \Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $lock->shouldReceive('block')->andThrow(new LockTimeoutException());
        Cache::shouldReceive('lock')->andReturn($lock);
        Cache::shouldReceive('get')->andReturnNull();
        $service = app(AppRateLimitService::class);
        // R6/F11: registered bucket name, see the rollback case above.
        $this->assertSame(-1, $service->hit('COUPON_CHECK_USER_RATE_LIMIT', 'k', 60));
    }

    // F-P-15-14: stale retained stages are swept, fresh ones kept.
    public function test_stage_sweeps_stale_retained_stage_directories(): void
    {
        $root = sys_get_temp_dir() . '/p15-' . bin2hex(random_bytes(4));
        mkdir($root, 0777, true);
        $stale = $root . '/.upload-stale';
        mkdir($stale . '/previous', 0777, true);
        touch($stale, time() - 90000);
        $fresh = $root . '/.upload-fresh';
        mkdir($fresh . '/previous', 0777, true);
        $zipPath = $root . '/pkg.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('file.txt', 'hello');
        $zip->close();
        $extractor = new SafeZipExtractor(new ZipArchive());
        $ok = $extractor->stage($zipPath, $root, fn ($contents) => is_file($contents . '/file.txt'));
        $this->assertTrue($ok);
        $this->assertDirectoryDoesNotExist($stale);
        $this->assertDirectoryExists($fresh);
    }

    // F-P-15-15 / 16 / 17
    public function test_login_unknown_email_and_reset_budget_and_code_consumption(): void
    {
        admin_setting(['password_limit_enable' => 0]);
        $service = app(LoginService::class);
        // unknown email still returns the generic failure (dummy verify runs)
        [$ok, $result] = $service->login('ghost@example.com', 'whatever-pass');
        $this->assertFalse($ok);
        $this->assertSame(400, $result[0]);

        $user = $this->createUser('victim@example.com', 'old-password');
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', $user->email), 123456, 300);
        // three failed resets from one IP exhaust that IP's budget for the email...
        for ($i = 0; $i < 3; $i++) {
            [$ok] = $service->resetPassword($user->email, '000000', 'new-password', '203.0.113.1');
            $this->assertFalse($ok);
        }
        [$ok, $result] = $service->resetPassword($user->email, '123456', 'new-password', '203.0.113.1');
        $this->assertFalse($ok);
        $this->assertSame(429, $result[0]);
        // ...but a different IP keeps its own budget: the code still works there.
        [$ok] = $service->resetPassword($user->email, '123456', 'new-password', '203.0.113.2');
        $this->assertTrue($ok);
        // and the code was consumed by the successful reset (F-P-15-17)
        $this->assertNull(Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $user->email)));
        [$ok] = $service->resetPassword($user->email, '123456', 'third-password', '203.0.113.3');
        $this->assertFalse($ok);
    }

    // F-P-15-18 / 19
    public function test_mail_link_throttle_and_redirect_encoding(): void
    {
        Queue::fake();
        admin_setting(['login_with_mail_link_enable' => 1, 'app_url' => 'https://panel.example']);
        $user = $this->createUser('link@example.com', 'some-password');
        $service = app(MailLinkService::class);
        [$ok] = $service->handleMailLink($user->email, 'dash&x=1#frag');
        $this->assertTrue($ok);
        $job = Queue::pushed(\App\Jobs\SendEmailJob::class)->first();
        $rp = new \ReflectionProperty($job, 'params'); $rp->setAccessible(true); $params = $rp->getValue($job); $link = $params['template_value']['link'] ?? null;
        if ($link === null) {
            $this->fail('could not read link from SendEmailJob payload: ' . json_encode($job));
        }
        $this->assertStringContainsString('redirect=' . rawurlencode('dash&x=1#frag'), $link);
        $this->assertStringNotContainsString('&x=1', $link);
        // second send inside 60s is throttled
        [$ok, $result] = $service->handleMailLink($user->email, 'dashboard');
        $this->assertFalse($ok);
        $this->assertSame(429, $result[0]);
        // external redirect falls back to dashboard for a fresh user
        $user2 = $this->createUser('link2@example.com', 'some-password');
        [$ok] = $service->handleMailLink($user2->email, 'https://evil.example/phish');
        $this->assertTrue($ok);
        $job2 = Queue::pushed(\App\Jobs\SendEmailJob::class)->last();
        $rp2 = new \ReflectionProperty($job2, 'params'); $rp2->setAccessible(true); $params2 = $rp2->getValue($job2); $link2 = $params2['template_value']['link'] ?? '';
        $this->assertStringContainsString('redirect=dashboard', $link2);
        $this->assertStringNotContainsString('evil.example', $link2);
    }

    // F-P-15-22 / 23
    public function test_remove_session_reports_whether_anything_was_deleted(): void
    {
        $user = $this->createUser('sess@example.com', 'some-password');
        $token = $user->createToken('web');
        $auth = new AuthService($user);
        $this->assertTrue($auth->removeSession((string) $token->accessToken->id));
        $this->assertFalse($auth->removeSession((string) $token->accessToken->id));
        $this->assertNull(AuthService::findUserByBearerToken('Bearer ' . $token->plainTextToken));
    }

    // F-P-15-25 / 26 helpers
    public function test_dns_label_guard_and_read_name(): void
    {
        $m = new \ReflectionMethod(DnsAuthoritative::class, 'queryA');
        $m->setAccessible(true);
        $this->assertNull($m->invoke(null, '127.0.0.1', str_repeat('a', 64) . '.example.com'));
        $read = new \ReflectionMethod(DnsAuthoritative::class, 'readName');
        $read->setAccessible(true);
        // name at offset 12: 3www7example0, plus a compression pointer at 30 -> 12
        $msg = str_repeat("\0", 12) . "\x03www\x07example\x00" . "\xC0\x0C";
        [$name, $end] = $read->invoke(null, $msg, 12);
        $this->assertSame('www.example', $name);
        $this->assertSame(25, $end);
        [$pname, $pend] = $read->invoke(null, $msg, 25);
        $this->assertSame('www.example', $pname);
        $this->assertSame(27, $pend);
    }

    // F-P-15-28 / 29 via the private validator + receive() guard
    public function test_health_ingest_binding_and_resource_validation(): void
    {
        $ingest = new HealthIngest(new JudgementEngine([]));
        $now = \Carbon\CarbonImmutable::now('UTC');
        $this->assertSame(0, $ingest->receive(['machine_id' => 5, 'reports' => []], $now, 7));
        $this->assertSame(0, $ingest->receive(['machine_id' => 0, 'reports' => []], $now));
        $validate = new \ReflectionMethod(HealthIngest::class, 'validateJudgementFields');
        $validate->setAccessible(true);
        $this->assertTrue($validate->invoke($ingest, ['resource' => ['cpu' => 42, 'note' => 'ok']]));
        $this->assertFalse($validate->invoke($ingest, ['resource' => ['nested' => ['x' => 1]]]));
        $this->assertFalse($validate->invoke($ingest, ['resource' => array_fill_keys(array_map(fn ($i) => "k{$i}", range(1, 40)), 1)]));
        $this->assertFalse($validate->invoke($ingest, ['resource' => ['blob' => str_repeat('a', 300)]]));
    }

    // Structural pins for the residual/cleanup items (fail on the parent tree).
    public function test_structural_pins(): void
    {
        $root = dirname(__DIR__, 3);
        $auth = file_get_contents($root . '/app/Providers/AuthServiceProvider.php');
        $this->assertStringNotContainsString('Facades\\Gate', $auth);
        $this->assertStringNotContainsString('protected $policies', $auth);
        $horizon = file_get_contents($root . '/app/Providers/HorizonServiceProvider.php');
        $this->assertStringNotContainsString('example@example.com', $horizon);
        $this->assertStringNotContainsString('use Illuminate\\Http\\Request;', $horizon);
        $plugin = file_get_contents($root . '/app/Providers/PluginServiceProvider.php');
        foreach (['Models\\Plugin', 'Facades\\Schema', 'Facades\\DB', 'Facades\\Log', 'WorkerStarting'] as $dead) {
            $this->assertStringNotContainsString($dead, $plugin, "dead import {$dead}");
        }
        $octane = file_get_contents($root . '/app/Providers/OctaneServiceProvider.php');
        $guardPos = strpos($octane, "bound('octane')");
        $tickPos = strpos($octane, "Octane::tick");
        $closePos = strpos($octane, '}', strpos($octane, '->seconds(30)'));
        $this->assertTrue($guardPos < $tickPos && $tickPos < $closePos);
        $protocol = file_get_contents($root . '/app/Providers/ProtocolServiceProvider.php');
        $this->assertStringNotContainsString("\n  public function", $protocol);
        $route = file_get_contents($root . '/app/Providers/RouteServiceProvider.php');
        $this->assertSame(2, substr_count($route, 'sort($routeFiles)'));
        $health = file_get_contents($root . '/app/Services/Autoheal/HealthIngest.php');
        $this->assertStringNotContainsString('Facades\\DB', $health);
        $register = file_get_contents($root . '/app/Services/Auth/RegisterService.php');
        $this->assertStringNotContainsString("HookManager::call('user.register.before', \$request)", $register);
        $this->assertStringContainsString('Cache::increment($registerIpKey)', $register);
        $enterprise = file_get_contents($root . '/app/Providers/EnterpriseServiceProvider.php');
        $this->assertStringNotContainsString('public function boot()', $enterprise);
    }
}
