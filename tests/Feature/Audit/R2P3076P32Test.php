<?php

namespace Tests\Feature\Audit;

use App\Exceptions\ApiException;
use App\Models\Plan;
use App\Models\Server;
use App\Models\Ticket;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\SuzuEndpointContractService;
use App\Services\SuzuOriginPreflightService;
use App\Services\TelegramService;
use App\Services\ThemeService;
use App\Services\TicketService;
use App\Services\TrafficBatchGuard;
use App\Services\TrafficResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P3-076 (P-32 singles): regression coverage for the six audited
 * service files. Each test names the finding it pins.
 */
class R2P3076P32Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.default', 'array');
        // Setting::flush() addresses the 'redis' store by name; point
        // it at the array driver (no phpredis extension on this host).
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'p32-' . Str::random(8) . '@example.com',
            'password' => bcrypt('password'),
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
            'balance' => 0, 'commission_balance' => 0, 'transfer_enable' => 0,
            'u' => 0, 'd' => 0, 'banned' => 0, 'is_admin' => 0, 'is_staff' => 0,
            'expired_at' => 0, 'remind_expire' => 1, 'remind_traffic' => 1,
            'created_at' => time(), 'updated_at' => time(),
        ], $overrides));
    }

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => null, 'transfer_enable' => 200, 'name' => 'P32 Plan',
            'speed_limit' => null, 'show' => 1, 'sort' => 0, 'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 29, Plan::PERIOD_RESET_TRAFFIC => 10],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null, 'sell' => 1, 'device_limit' => null,
            'created_at' => time(), 'updated_at' => time(),
        ], $overrides));
    }

    // ---------- SuzuOriginPreflightService ----------

    private function makePreflight(): array
    {
        $user = $this->makeUser(['uuid' => '11111111-2222-3333-4444-555555555555']);
        config()->set('suzu_endpoint.probe.user_id', $user->id);
        config()->set('suzu_endpoint.probe.singbox_binary', '/nonexistent/sing-box');
        config()->set('suzu_endpoint.probe.connect_timeout', 2);
        config()->set('suzu_endpoint.probe.io_timeout', 2);
        $server = Server::create([
            'name' => 'P32 WS node', 'type' => Server::TYPE_VLESS,
            'host' => 'ws.example.test', 'port' => 59990, 'server_port' => 59990,
            'rate' => '1', 'enabled' => true,
            'protocol_settings' => [
                'tls' => 1, 'network' => 'ws',
                'tls_settings' => ['server_name' => 'ws.example.test', 'allow_insecure' => false],
                'network_settings' => ['path' => '/ws', 'headers' => ['Host' => 'ws.example.test']],
            ],
        ]);
        $contract = app(SuzuEndpointContractService::class)->snapshotFromServer($server)['contract'];
        return [$contract, app(SuzuOriginPreflightService::class)];
    }

    public function test_f3203_missing_contract_port_is_error_not_type_error(): void
    {
        [$contract, $preflight] = $this->makePreflight();
        // Null both ports on the in-memory contract only: the schema
        // forbids a NULL client_port, and verifyIntegrity() compares
        // the live node's hash against contract_hash, so the port
        // fields can be exercised in memory without touching the DB.
        $contract->server_port = null;
        $contract->client_port = null;

        $result = $preflight->run($contract, '127.0.0.1');
        $this->assertSame('error', $result['overall']);
        $check = collect($result['checks'])->firstWhere('name', 'contract_port');
        $this->assertNotNull($check);
        $this->assertFalse($check['ok']);
    }

    public function test_f3206_invalid_target_ip_is_rejected_before_probing(): void
    {
        [$contract, $preflight] = $this->makePreflight();
        $result = $preflight->run($contract, 'not-an-ip');
        $this->assertSame('error', $result['overall']);
        $check = collect($result['checks'])->firstWhere('name', 'target_ip');
        $this->assertNotNull($check);
        $this->assertFalse($check['ok']);
    }

    public function test_f3204_missing_probe_user_is_a_credential_error(): void
    {
        [$contract, $preflight] = $this->makePreflight();
        config()->set('suzu_endpoint.probe.user_id', 99999999);
        $result = $preflight->run($contract, '127.0.0.1');
        $this->assertSame('error', $result['overall']);
        $check = collect($result['checks'])->firstWhere('name', 'probe_credential');
        $this->assertNotNull($check);
        $this->assertFalse($check['ok']);
    }

    public function test_f3205_san_wildcard_covers_exactly_one_label(): void
    {
        $m = new \ReflectionMethod(SuzuOriginPreflightService::class, 'sanMatches');
        $m->setAccessible(true);
        $this->assertTrue($m->invoke(null, '*.example.com', 'a.example.com'));
        $this->assertFalse($m->invoke(null, '*.example.com', 'example.com'));
        $this->assertFalse($m->invoke(null, '*.example.com', 'a.b.example.com'));
        $this->assertTrue($m->invoke(null, 'example.com', 'example.com'));
        $this->assertFalse($m->invoke(null, 'example.com', 'a.example.com'));
    }

    // ---------- TelegramService ----------

    public function test_f3211_empty_token_is_a_configuration_error(): void
    {
        // The check fires at call time, not in the constructor: DI
        // resolution in token-less contexts (webhook validation,
        // plugin installation) must keep working.
        $service = new TelegramService('');
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('Telegram bot token is not configured');
        $service->getMe();
    }

    public function test_f3208_f3210_send_message_posts_json_and_escapes_markdownv2(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
        $service = new TelegramService('tok-p32');
        $service->sendMessage(42, 'a_b.c! (x)', 'MarkdownV2');

        Http::assertSent(function (Request $request) {
            $text = $request['text'] ?? null;
            return $request->method() === 'POST'
                && str_contains($request->url(), 'sendMessage')
                && !str_contains($request->url(), '?')
                && $text === 'a\_b\.c\! \(x\)';
        });
    }

    public function test_f3210_legacy_markdown_escapes_all_reserved_chars(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
        $service = new TelegramService('tok-p32');
        $service->sendMessage(42, 'a_b*c[d', 'MARKDOWN');

        Http::assertSent(function (Request $request) {
            return ($request['text'] ?? null) === 'a\_b\*c\[d';
        });
    }

    public function test_f3212_api_error_is_not_double_wrapped(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'chat not found'])]);
        $service = new TelegramService('tok-p32');
        try {
            $service->getMe();
            $this->fail('expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame('Telegram API 错误: chat not found', $e->getMessage());
        }
    }

    // ---------- ThemeService ----------

    private function makeThemeDir(string $base, string $name, string $config): string
    {
        $dir = $base . '/' . $name;
        File::ensureDirectoryExists($dir);
        File::put($dir . '/config.json', $config);
        File::put($dir . '/dashboard.blade.php', 'x');
        return $dir;
    }

    public function test_f3215_scalar_theme_config_does_not_crash_get_list(): void
    {
        $base = base_path('storage/theme');
        $dir = $this->makeThemeDir($base, 'p32scalar', '42');
        try {
            $list = (new ThemeService())->getList();
            $this->assertArrayNotHasKey('p32scalar', $list);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_f3219_list_reads_config_from_the_enumerated_directory(): void
    {
        $systemDir = $this->makeThemeDir(base_path('theme'), 'p32dual', json_encode(['name' => 'system-copy']));
        $userDir = $this->makeThemeDir(base_path('storage/theme'), 'p32dual', json_encode(['name' => 'user-copy']));
        try {
            $list = (new ThemeService())->getList();
            // The user entry is merged after the system entry under the
            // same key; its config must come from the user directory.
            $this->assertSame('user-copy', $list['p32dual']['name'] ?? null);
        } finally {
            File::deleteDirectory($systemDir);
            File::deleteDirectory($userDir);
        }
    }

    public function test_f3214_symlinked_theme_directory_is_not_resolved(): void
    {
        $base = base_path('storage/theme');
        File::ensureDirectoryExists($base);
        $target = $this->makeThemeDir(sys_get_temp_dir(), 'p32linktarget', json_encode(['name' => 'x']));
        $link = $base . '/p32link';
        symlink($target, $link);
        try {
            $this->assertNull((new ThemeService())->getThemePath('p32link'));
            $this->assertFalse((new ThemeService())->exists('p32link'));
        } finally {
            unlink($link);
            File::deleteDirectory($target);
        }
    }

    public function test_f3218_switch_removes_stale_public_files(): void
    {
        $dir = $this->makeThemeDir(base_path('storage/theme'), 'p32switch', json_encode(['name' => 'p32switch']));
        $public = public_path('theme/p32switch');
        File::ensureDirectoryExists($public);
        File::put($public . '/stale.txt', 'old');
        try {
            $this->assertTrue((new ThemeService())->switch('p32switch'));
            $this->assertFileDoesNotExist($public . '/stale.txt');
            $this->assertFileExists($public . '/dashboard.blade.php');
        } finally {
            File::deleteDirectory($dir);
            File::deleteDirectory($public);
        }
    }

    // ---------- TicketService ----------

    public function test_f3222_owner_reply_with_string_id_is_not_a_staff_reply(): void
    {
        $owner = $this->makeUser();
        $ticket = Ticket::create([
            'user_id' => $owner->id, 'subject' => 's', 'level' => 1, 'status' => 0,
            'reply_status' => Ticket::REPLY_STATUS_REPLIED,
            'created_at' => time(), 'updated_at' => time(),
        ]);
        $message = (new TicketService())->reply($ticket, 'mine', (string) $owner->id);
        $this->assertNotFalse($message);
        $this->assertSame(Ticket::REPLY_STATUS_WAITING, (int) $ticket->fresh()->reply_status);
    }

    public function test_f3224_duplicate_create_rolls_back_exactly_once(): void
    {
        $owner = $this->makeUser();
        $service = new TicketService();
        $service->createTicket($owner->id, 'first', 1, 'hello');

        $levelBefore = DB::transactionLevel();
        DB::beginTransaction();
        try {
            try {
                $service->createTicket($owner->id, 'second', 1, 'again');
                $this->fail('expected ApiException for duplicate open ticket');
            } catch (ApiException) {
                // expected
            }
            // The caller's outer transaction level must be intact:
            // the former double rollBack unwound one level too many.
            $this->assertSame($levelBefore + 1, DB::transactionLevel());
        } finally {
            DB::rollBack();
        }
        $this->assertSame(1, Ticket::where('user_id', $owner->id)->count());
    }

    // ---------- TrafficBatchGuard ----------

    public function test_f3231_receipt_hash_conflict_on_replay(): void
    {
        $key = TrafficBatchGuard::keyForBatchId(7, 'p32-batch', 0);
        $hash = hash('sha256', 'payload');
        $this->assertSame(TrafficBatchGuard::RECEIPT_OK,
            TrafficBatchGuard::receiveIdentified($key, 7, $hash, '{}', 'receipt-A'));
        $this->assertSame(TrafficBatchGuard::RECEIPT_CONFLICT,
            TrafficBatchGuard::receiveIdentified($key, 7, $hash, '{}', 'receipt-B'));
        $this->assertSame(TrafficBatchGuard::RECEIPT_REPLAY,
            TrafficBatchGuard::receiveIdentified($key, 7, $hash, '{}', 'receipt-A'));
        // Backfill path: a first receipt without a hash, then with one.
        $key2 = TrafficBatchGuard::keyForBatchId(7, 'p32-batch-2', 0);
        $this->assertSame(TrafficBatchGuard::RECEIPT_OK,
            TrafficBatchGuard::receiveIdentified($key2, 7, $hash, '{}', null));
        $this->assertSame(TrafficBatchGuard::RECEIPT_REPLAY,
            TrafficBatchGuard::receiveIdentified($key2, 7, $hash, '{}', 'receipt-C'));
        $stored = DB::table('suzu_traffic_batches')->where('batch_hash', $key2)->value('receipt_hash');
        $this->assertSame('receipt-C', $stored);
    }

    public function test_f3227_note_batch_processed_is_scoped_to_the_server(): void
    {
        $key = TrafficBatchGuard::keyForBatchId(7, 'p32-batch-3', 0);
        $hash = hash('sha256', 'payload3');
        TrafficBatchGuard::receiveIdentified($key, 7, $hash, '{}', 'receipt-X');
        foreach ([TrafficBatchGuard::PROCESSOR_FETCH, TrafficBatchGuard::PROCESSOR_STAT_USER, TrafficBatchGuard::PROCESSOR_STAT_SERVER] as $processor) {
            $this->assertTrue(TrafficBatchGuard::claim($key, 7, $processor));
        }
        $this->assertFalse(TrafficBatchGuard::noteBatchProcessed($key, 999));
        $this->assertTrue(TrafficBatchGuard::noteBatchProcessed($key, 7));
    }

    public function test_f3228_reserve_receipt_roundtrip_and_conflict(): void
    {
        $receipt = hash('sha256', 'receipt-key');
        $digest = hash('sha256', 'digest');
        $this->assertTrue(TrafficBatchGuard::reserveReceipt($receipt, 7, 'b1', $digest));
        $this->assertFalse(TrafficBatchGuard::reserveReceipt($receipt, 7, 'b1', $digest));
        $this->expectException(\App\Exceptions\TrafficBatchConflictException::class);
        TrafficBatchGuard::reserveReceipt($receipt, 7, 'b1', hash('sha256', 'other'));
    }

    // ---------- TrafficResetService ----------

    public function test_f3237_email_masking_shape(): void
    {
        $m = new \ReflectionMethod(TrafficResetService::class, 'maskEmail');
        $m->setAccessible(true);
        $this->assertSame('j***@example.com', $m->invoke(null, 'john@example.com'));
        $this->assertSame('***', $m->invoke(null, 'not-an-email'));
        $this->assertNull($m->invoke(null, null));
    }

    public function test_f3236_reset_metadata_is_bound_to_its_user(): void
    {
        $plan = $this->makePlan();
        $userA = $this->makeUser(['plan_id' => $plan->id, 'expired_at' => time() + 86400, 'u' => 10, 'd' => 10]);
        $userB = $this->makeUser(['plan_id' => $plan->id, 'expired_at' => time() + 86400, 'u' => 20, 'd' => 20]);

        $service = new TrafficResetService();
        $prop = new \ReflectionProperty(TrafficResetService::class, 'resetLogMetadata');
        $prop->setAccessible(true);
        $prop->setValue($service, ['user_id' => (int) $userA->id, 'data' => ['reason' => 'for A', 'admin_id' => 9]]);

        // A reset for B must neither consume nor receive A's metadata.
        $this->assertTrue($service->performReset($userB->fresh(), TrafficResetLog::SOURCE_MANUAL));
        $logB = TrafficResetLog::where('user_id', $userB->id)->latest('id')->first();
        $this->assertNotNull($logB);
        $this->assertNull($logB->metadata);
        $this->assertSame((int) $userA->id, $prop->getValue($service)['user_id'] ?? null);

        // And A's own reset still receives it.
        $this->assertTrue($service->performReset($userA->fresh(), TrafficResetLog::SOURCE_MANUAL));
        $logA = TrafficResetLog::where('user_id', $userA->id)->latest('id')->first();
        $this->assertSame('for A', $logA->metadata['reason'] ?? null);
    }
}
