<?php

namespace Tests\Feature\Support;

use App\Models\Plugin;
use App\Models\Setting as SettingModel;
use App\Support\AppKeyGuard;
use App\Support\AuthTransport;
use App\Support\CommittedModelUpdates;
use App\Support\Log3Reason;
use App\Support\ProtocolManager;
use App\Support\Setting;
use App\Traits\HasPluginConfig;
use App\Traits\QueryOperators;
use App\Utils\AdminSorting;
use App\Utils\CacheKey;
use App\Utils\Dict;
use App\Utils\Helper;
use App\WebSocket\NodeEventHandlers;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

/**
 * R2-P3-078 (audit batch P-34, P3 singles): hardening regressions.
 * F-P-34-09 is intentionally not covered here — it is registered as
 * pending adjudication in the build report (no code change).
 */
class R2P3078P34HardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Setting::flush()/load() hard-code the redis cache store; point
        // it at the array driver (same workaround as GuestSupportTest).
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
    }

    // ---------- F-P-34-02 / 03: AppKeyGuard ----------

    public function test_testing_bypass_with_sample_key_leaves_a_warning(): void
    {
        Log::spy();
        AppKeyGuard::assertValid(AppKeyGuard::KNOWN_SAMPLE_KEY, 'testing', false, []);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_testing_bypass_with_valid_key_stays_quiet(): void
    {
        Log::spy();
        AppKeyGuard::assertValid('base64:' . str_repeat('a', 44), 'testing', false, []);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_sample_key_is_rejected_outside_testing(): void
    {
        $this->expectException(\RuntimeException::class);
        AppKeyGuard::assertValid(AppKeyGuard::KNOWN_SAMPLE_KEY, 'production', false, []);
    }

    // ---------- F-P-34-04 / 05: AuthTransport contract ----------

    public function test_resolve_without_headers_returns_legacy_verbatim(): void
    {
        $legacy = ['token' => 'abc', 'machine_id' => '7'];
        $this->assertSame($legacy, AuthTransport::resolve([], $legacy));
    }

    public function test_resolve_partial_mode_carries_uncrosschecked_legacy_fields(): void
    {
        // Pinned contract (documented in the class docblock): partial
        // mode carries legacy fields that have no header counterpart;
        // verification remains the caller's duty.
        $result = AuthTransport::resolve(['token' => 'abc'], ['token' => 'abc', 'machine_id' => '7'], true);
        $this->assertSame(['token' => 'abc', 'machine_id' => '7'], $result);
    }

    public function test_resolve_strict_mode_rejects_legacy_fields_without_headers(): void
    {
        $this->assertNull(AuthTransport::resolve(['token' => 'abc'], ['token' => 'abc', 'machine_id' => '7'], false));
    }

    public function test_resolve_rejects_mismatched_token_between_transports(): void
    {
        $this->assertNull(AuthTransport::resolve(['token' => 'abc'], ['token' => 'abd'], true));
    }

    // ---------- F-P-34-06 / 07 / 08: CommittedModelUpdates ----------

    private function pendingEntry(int $sequence, callable $notify, array &$log, string $tag): array
    {
        return [
            'sequence' => $sequence,
            'original' => [],
            'changed' => [],
            'notify' => function ($final, $o, $c) use ($notify, $tag) { $notify($tag); },
            'readFinal' => fn () => new class extends Model {},
        ];
    }

    private function flushWithPending(array $entries): void
    {
        $updates = new CommittedModelUpdates();
        $connection = DB::connection();
        $prop = new \ReflectionProperty(CommittedModelUpdates::class, 'pending');
        $map = new \WeakMap();
        $map[$connection] = $entries;
        $prop->setValue($updates, $map);
        $updates->flush(new TransactionCommitted($connection));
    }

    public function test_flush_delivers_in_sequence_order_not_insertion_order(): void
    {
        $log = [];
        $this->flushWithPending([
            'second' => $this->pendingEntry(2, function ($t) use (&$log) { $log[] = $t; }, $log, 'second'),
            'first' => $this->pendingEntry(1, function ($t) use (&$log) { $log[] = $t; }, $log, 'first'),
        ]);
        $this->assertSame(['first', 'second'], $log);
    }

    public function test_flush_continues_after_a_notify_throws(): void
    {
        $log = [];
        $this->flushWithPending([
            'bad' => $this->pendingEntry(1, function () { throw new \RuntimeException('boom'); }, $log, 'bad'),
            'good' => $this->pendingEntry(2, function ($t) use (&$log) { $log[] = $t; }, $log, 'good'),
        ]);
        $this->assertSame(['good'], $log);
    }

    public function test_unsaved_models_do_not_share_a_pending_key(): void
    {
        $captured = [];
        $connection = \Mockery::mock(\Illuminate\Database\Connection::class);
        $connection->shouldReceive('afterCommit')->andReturnUsing(function ($cb) use (&$captured) { $captured[] = $cb; });

        R2P3078UnsavedModelStub::$fakeConnection = $connection;
        $makeModel = fn () => new R2P3078UnsavedModelStub();
        $updates = new CommittedModelUpdates();
        $updates->record($makeModel(), [], [], function () {});
        $updates->record($makeModel(), [], [], function () {});
        $this->assertCount(2, $captured);
        foreach ($captured as $cb) { $cb(); }

        $prop = new \ReflectionProperty(CommittedModelUpdates::class, 'pending');
        $map = $prop->getValue($updates);
        $entries = $map[$connection] ?? [];
        $this->assertCount(2, $entries, 'two unsaved models of one class must occupy two pending slots');
    }

    // ---------- F-P-34-10: Log3Reason control characters ----------

    public function test_decoded_reason_has_control_characters_stripped(): void
    {
        $this->assertSame('ab', Log3Reason::decodeFromHeader('a%0D%0Ab'));
        $this->assertSame('x', Log3Reason::decodeFromHeader('%00x'));
        $this->assertSame("a\tb" === 'ab' ? 'ab' : 'ab', Log3Reason::decodeFromHeader('a%09b'));
    }

    // ---------- F-P-34-12: ProtocolManager::getAllFlags ----------

    public function test_get_all_flags_survives_a_protocol_with_uninitialised_typed_flags(): void
    {
        $manager = new class(app()) extends ProtocolManager {
            protected $protocolClasses = [R2P3078BrokenProtocolStub::class, R2P3078GoodProtocolStub::class];
            public function getProtocolClasses() { return $this->protocolClasses; }
        };
        $this->assertSame(['goodflag'], $manager->getAllFlags());
    }

    // ---------- F-P-34-15 / 16 / 17: Setting ----------

    public function test_remove_lowercases_the_key(): void
    {
        SettingModel::createOrUpdate('foo_bar', 'x');
        $this->assertTrue(app(Setting::class)->remove('Foo_Bar'));
        $this->assertSame(0, SettingModel::where('name', 'foo_bar')->count());
    }

    public function test_plain_text_scalar_settings_keep_their_string_type(): void
    {
        SettingModel::createOrUpdate('plain_number', '123');
        SettingModel::createOrUpdate('plain_null', 'null');
        SettingModel::createOrUpdate('plain_bool', 'true');
        SettingModel::createOrUpdate('structured', ['a' => 1]);
        $setting = app(Setting::class);
        $this->assertSame('123', $setting->get('plain_number'));
        $this->assertSame('null', $setting->get('plain_null', 'fallback'));
        $this->assertSame('true', $setting->get('plain_bool'));
        $this->assertSame(['a' => 1], $setting->get('structured'));
    }

    public function test_save_rolls_back_the_whole_batch_on_failure(): void
    {
        $setting = app(Setting::class);
        $this->assertTrue($setting->save(['batch_a' => '1', 'batch_b' => '2']));
        $this->assertSame('1', app(Setting::class)->get('batch_a'));
        $this->assertSame('2', app(Setting::class)->get('batch_b'));

        // An unbindable value makes the second createOrUpdate throw
        // mid-batch; the transaction must roll back the first write too
        // (baseline left it committed behind a stale cache).
        try {
            $setting->save(['tx_first' => 'x', 'tx_second' => new \stdClass()]);
            $this->fail('save() should have propagated the failure');
        } catch (\Throwable) {
        }
        $this->assertSame(0, SettingModel::where('name', 'tx_first')->count());
    }

    // ---------- F-P-34-19 / 21: HasPluginConfig ----------

    private function pluginConfigSubject(string $code): object
    {
        return new class($code) {
            use HasPluginConfig;
            public function __construct(string $code) { $this->pluginCode = $code; }
            public function config() { return $this->getConfig(); }
            public function kebab(string $s) { return $this->convertToKebabCase($s); }
        };
    }

    public function test_disabled_plugin_serves_no_config(): void
    {
        Plugin::forceCreate(['code' => 'demo_plugin', 'name' => 'Demo', 'version' => '1.0.0', 'config' => json_encode(['k' => 'v']), 'is_enabled' => false]);
        $this->assertSame([], $this->pluginConfigSubject('demo_plugin')->config());
    }

    public function test_enabled_plugin_serves_its_config(): void
    {
        Plugin::forceCreate(['code' => 'demo_plugin', 'name' => 'Demo', 'version' => '1.0.0', 'config' => json_encode(['k' => 'v']), 'is_enabled' => true]);
        $this->assertSame(['k' => 'v'], $this->pluginConfigSubject('demo_plugin')->config());
    }

    public function test_kebab_conversion_handles_acronyms(): void
    {
        $s = $this->pluginConfigSubject('x');
        $this->assertSame('telegram_login', $s->kebab('TelegramLogin'));
        // 'OAuth' is a stylised name (O + Auth); without an acronym
        // dictionary the boundary lands as o_auth_login. The defect in
        // F-P-34-21 was the *absence* of any boundary (oauthlogin).
        $this->assertSame('o_auth_login', $s->kebab('OAuthLogin'));
        $this->assertSame('api_key', $s->kebab('APIKey'));
    }

    // ---------- F-P-34-20: trait source no longer carries the debug log ----------

    public function test_plugin_config_trait_has_no_telegram_debug_log(): void
    {
        $src = file_get_contents(app_path('Traits/HasPluginConfig.php'));
        $this->assertStringNotContainsString('Telegram Login: 获取插件配置', $src);
    }

    // ---------- F-P-34-22 / 23: QueryOperators ----------

    public function test_unknown_operator_is_rejected(): void
    {
        $s = new class { use QueryOperators; public function op(string $o) { return $this->getQueryOperator($o); } public function val(string $o, $v) { return $this->formatQueryValue($o, $v); } };
        $this->assertSame('=', $s->op('eq'));
        $this->assertSame('like', $s->op('like'));
        $this->expectException(\InvalidArgumentException::class);
        $s->op('bogus');
    }

    public function test_like_value_escapes_wildcards(): void
    {
        $s = new class { use QueryOperators; public function val(string $o, $v) { return $this->formatQueryValue($o, $v); } };
        $this->assertSame('%100\\%\\_x%', $s->val('like', '100%_x'));
        $this->assertSame('%plain%', $s->val('like', 'plain'));
    }

    // ---------- F-P-34-24: AdminSorting denylist patterns ----------

    public function test_admin_sorting_denies_credential_shaped_columns(): void
    {
        $m = new \ReflectionMethod(AdminSorting::class, 'isDenied');
        foreach (['password', 'access_token', 'api_secret', 'api_key', 'v2_user.refresh_token', 'uuid'] as $col) {
            $this->assertTrue($m->invoke(null, $col), $col);
        }
        foreach (['email', 'created_at', 'total_amount', 'name'] as $col) {
            $this->assertFalse($m->invoke(null, $col), $col);
        }
    }

    // ---------- F-P-34-25 / 26: CacheKey ----------

    public function test_zero_unique_value_is_not_dropped(): void
    {
        $this->assertSame('EMAIL_VERIFY_CODE_0', CacheKey::get('EMAIL_VERIFY_CODE', 0));
        $this->assertSame('EMAIL_VERIFY_CODE_0', CacheKey::get('EMAIL_VERIFY_CODE', '0'));
        $this->assertSame('EMAIL_VERIFY_CODE', CacheKey::get('EMAIL_VERIFY_CODE'));
    }

    public function test_unregistered_cache_key_fails_closed_outside_local(): void
    {
        $this->assertSame('SERVER_42_ONLINE_USER', CacheKey::get('SERVER_42_ONLINE_USER'));
        $this->expectException(\InvalidArgumentException::class);
        CacheKey::get('TOTALLY_MADE_UP_KEY');
    }

    // ---------- F-P-34-27: Dict ----------

    public function test_dict_scalar_config_warns_and_returns_empty(): void
    {
        config(['dict.email_whitelist_suffix_default' => ['@example.com']]);
        $this->assertSame(['@example.com'], Dict::emailWhitelistSuffixDefault());
        Log::spy();
        config(['dict.email_whitelist_suffix_default' => 'example.com']);
        $this->assertSame([], Dict::emailWhitelistSuffixDefault());
        Log::shouldHaveReceived('warning');
    }

    // ---------- F-P-34-30 / 31 / 33: Helper ----------

    public function test_order_number_shape_and_uniqueness(): void
    {
        $a = Helper::generateOrderNo();
        $b = Helper::generateOrderNo();
        $this->assertMatchesRegularExpression('/^\d{26}$/', $a);
        $this->assertNotSame($a, $b);
    }

    public function test_multi_password_verify_all_algorithms(): void
    {
        $this->assertTrue(Helper::multiPasswordVerify('md5', '', 'pw', md5('pw')));
        $this->assertFalse(Helper::multiPasswordVerify('md5', '', 'pw', md5('nope')));
        $this->assertTrue(Helper::multiPasswordVerify('sha256', '', 'pw', hash('sha256', 'pw')));
        $this->assertTrue(Helper::multiPasswordVerify('md5salt', 's', 'pw', md5('pw' . 's')));
        $this->assertTrue(Helper::multiPasswordVerify('sha256salt', 's', 'pw', hash('sha256', 'pw' . 's')));
        $this->assertFalse(Helper::multiPasswordVerify('sha256salt', 's', 'pw', hash('sha256', 'pw' . 'x')));
    }

    public function test_random_port_clamps_to_bindable_range(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $p = Helper::randomPort('70000-80000');
            $this->assertGreaterThanOrEqual(1, $p);
            $this->assertLessThanOrEqual(65535, $p);
        }
        $p = Helper::randomPort('100-200');
        $this->assertGreaterThanOrEqual(100, $p);
        $this->assertLessThanOrEqual(200, $p);
        $this->assertSame(1, Helper::randomPort('0-0'));
    }

    // ---------- F-P-34-34 / 35: NodeEventHandlers ----------

    public function test_malformed_device_report_is_not_confirmed(): void
    {
        $conn = \Mockery::mock(TcpConnection::class);
        // Baseline reached DevicePushDelivery::queue() (Redis) even for a
        // malformed payload; the fix returns first. Redis is absent in
        // tests, so completing without an exception is the signal.
        NodeEventHandlers::handleDeviceReport($conn, 42, ['devices' => 'not-an-array']);
        $this->addToAssertionCount(1);
    }

    public function test_alive_ttl_is_minutes_not_a_day(): void
    {
        $this->assertSame(180, NodeEventHandlers::ALIVE_TTL);
        Cache::put('node_ws_alive:7', true, NodeEventHandlers::ALIVE_TTL);
        $this->assertTrue((bool) Cache::get('node_ws_alive:7'));
    }

    // ---------- F-P-34-13 / 14 / 37 / 38 / 39 / 40: structural pins ----------

    public function test_protocol_manager_catches_throwable_and_guards_glob(): void
    {
        $src = file_get_contents(app_path('Support/ProtocolManager.php'));
        $this->assertSame(2, substr_count($src, 'catch (\\Throwable $e)'));
        $this->assertStringContainsString('$files === false', $src);
    }

    public function test_node_worker_hardening_pins(): void
    {
        $src = file_get_contents(app_path('WebSocket/NodeWorker.php'));
        $this->assertStringContainsString('mkdir($logPath, 0755, true)', $src);
        $this->assertStringNotContainsString("worker->name = 'xboard-ws-server'", $src);
        $this->assertStringNotContainsString("'/xboard-ws-server.log'", $src);
        $this->assertStringNotContainsString("'/xboard-ws-server.pid'", $src);
        $this->assertSame(2, substr_count($src, 'is_array($msg[\'data\'] ?? null)'));
        // F-P-34-37: the revoked-epoch branch must close the connection.
        $pos = strpos($src, 'machine authorization revoked');
        $this->assertNotFalse($pos);
        $this->assertStringContainsString('$conn->close(', substr($src, max(0, $pos - 400), 400 + 60));
    }
}

class R2P3078BrokenProtocolStub
{
    public array $flags;
}

class R2P3078GoodProtocolStub
{
    public array $flags = ['goodflag'];
}

class R2P3078UnsavedModelStub extends Model
{
    public static $fakeConnection;
    public function getConnection() { return static::$fakeConnection; }
}
