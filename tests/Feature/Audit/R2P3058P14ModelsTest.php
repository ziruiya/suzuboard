<?php
namespace Tests\Feature\Audit;

use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerLog;
use App\Models\ServerMachine;
use App\Models\Setting;
use App\Models\ShardMove;
use App\Models\SubscribeTemplate;
use App\Models\SuzuEndpointContract;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\TrafficPendingCheck;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Observers\PlanObserver;
use App\Observers\ServerObserver;
use App\Services\TrafficResetService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;
use ReflectionMethod;
use Tests\TestCase;

/** R2-P3-058 / P-14 residual model & observer items (F-P-14-02..15, 17..28). */
class R2P3058P14ModelsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
    }

    private function makeServer(array $attrs = []): Server
    {
        $s = new Server();
        $s->forceFill(array_merge([
            'name' => 'n1', 'type' => 'vless', 'host' => '127.0.0.1',
            'port' => 443, 'server_port' => 443, 'show' => 1, 'enabled' => 1,
            'rate' => 1, 'sort' => 0,
        ], $attrs));
        $s->save();
        return $s;
    }

    public function test_02_routes_null_route_ids_returns_empty(): void
    {
        $s = $this->makeServer(['route_ids' => null, 'group_ids' => null]);
        $this->assertCount(0, $s->routes());
        $this->assertCount(0, $s->groups());
    }

    public function test_03_current_rate_overnight_and_malformed_ranges(): void
    {
        $s = $this->makeServer([
            'rate' => 1, 'rate_time_enable' => true,
            'rate_time_ranges' => [['start' => '22:00', 'end' => '06:00', 'rate' => 2]],
        ]);
        Carbon::setTestNow(Carbon::parse('2026-01-01 23:30'));
        $this->assertSame(2.0, $s->getCurrentRate());
        Carbon::setTestNow(Carbon::parse('2026-01-01 03:00'));
        $this->assertSame(2.0, $s->getCurrentRate());
        Carbon::setTestNow(Carbon::parse('2026-01-01 12:00'));
        $this->assertSame(1.0, $s->getCurrentRate());
        $s2 = $this->makeServer([
            'rate' => 3, 'rate_time_enable' => true,
            'rate_time_ranges' => [['start' => '22:00']],
        ]);
        $this->assertSame(3.0, $s2->getCurrentRate());
        Carbon::setTestNow();
    }

    public function test_04_normalize_type_case_insensitive_alias(): void
    {
        $this->assertSame('hysteria', Server::normalizeType('Hysteria2'));
        $this->assertSame('vmess', Server::normalizeType('V2RAY'));
        $this->assertSame('vless', Server::normalizeType('VLESS'));
        $this->assertTrue(Server::isValidType('Hysteria2'));
        $this->assertFalse(Server::isValidType('bogus-type'));
        $this->assertTrue(Server::isValidType(null)); // nullable contract (middleware)
    }

    public function test_05_protocol_settings_single_track_mutator(): void
    {
        $this->assertArrayNotHasKey('protocol_settings', (new Server())->getCasts());
        $s = $this->makeServer(['type' => 'vless']);
        $s->protocol_settings = ['tls' => 1];
        $got = $s->protocol_settings;
        $this->assertIsArray($got);
        $this->assertSame(1, $got['tls']);
    }

    public function test_07_08_is_online_uses_constant_and_status_type(): void
    {
        $src = file_get_contents(app_path('Models/Server.php'));
        $this->assertStringContainsString('self::CHECK_INTERVAL > $this->last_check_at', $src);
        $this->assertStringContainsString('@property-read int $available_status', $src);
        $s = $this->makeServer();
        // last_check_at / last_push_at are Cache-backed Attribute
        // accessors, not columns - seed the cache they read.
        Cache::put(\App\Utils\CacheKey::get('SERVER_VLESS_LAST_CHECK_AT', $s->id), time() - 10);
        Cache::put(\App\Utils\CacheKey::get('SERVER_VLESS_LAST_PUSH_AT', $s->id), time() - 10);
        $this->assertSame(1, $s->is_online);
        $this->assertSame(Server::STATUS_ONLINE, $s->available_status);
    }

    public function test_09_server_group_matches_string_and_int_json_forms(): void
    {
        $g = new ServerGroup();
        $g->forceFill(['name' => 'g1']);
        $g->save();
        $a = $this->makeServer(['name' => 'str-form']);
        DB::table('v2_server')->where('id', $a->id)->update(['group_ids' => json_encode([(string) $g->id])]);
        $b = $this->makeServer(['name' => 'int-form', 'group_ids' => [$g->id]]);
        $this->makeServer(['name' => 'other', 'group_ids' => [$g->id + 99]]);
        $names = $g->servers()->pluck('name')->sort()->values()->all();
        $this->assertSame(['int-form', 'str-form'], $names);
        $this->assertSame(2, $g->server_count);
    }

    public function test_10_server_log_has_no_unused_db_import(): void
    {
        $src = file_get_contents(app_path('Models/ServerLog.php'));
        $this->assertStringNotContainsString('Facades\\DB', $src);
        $this->assertInstanceOf(ServerLog::class, new ServerLog());
    }

    public function test_11_machine_unknown_role_is_neither_landing_nor_relay(): void
    {
        $m = new ServerMachine();
        $m->forceFill(['role' => 'landng']); // misspelled
        $this->assertFalse($m->isLandingRole());
        $this->assertFalse($m->isRelayRole());
        $this->assertFalse($m->hasValidRole());
        $m->forceFill(['role' => 'landing']);
        $this->assertTrue($m->isLandingRole());
        $this->assertTrue($m->hasValidRole());
    }

    public function test_12_setting_create_or_update_rejects_internal_group(): void
    {
        DB::table('v2_settings')->insert([
            'name' => 'node_state:1:config', 'value' => '1:abc',
            'group' => Setting::NODE_REVISION_GROUP,
        ]);
        $this->expectException(LogicException::class);
        Setting::createOrUpdate('node_state:1:config', '9:zzz');
    }

    public function test_12b_setting_create_or_update_normal_path(): void
    {
        Setting::createOrUpdate('plain_key', 'v1');
        Setting::createOrUpdate('plain_key', 'v2');
        $this->assertSame(1, DB::table('v2_settings')->where('name', 'plain_key')->count());
        $this->assertSame('v2', DB::table('v2_settings')->where('name', 'plain_key')->value('value'));
    }

    public function test_13_setting_numeric_strings_keep_string_form(): void
    {
        $mk = fn ($v) => (new Setting())->forceFill(['value' => $v]);
        $this->assertSame('-5', $mk('-5')->getContentValue());
        $this->assertSame('1e5', $mk('1e5')->getContentValue());
        $this->assertSame('42', $mk('42')->getContentValue());
        $this->assertSame(['a' => 1], $mk('{"a":1}')->getContentValue());
        $this->assertSame('plain', $mk('plain')->getContentValue());
    }

    public function test_14_shard_move_verify_first_at_cast(): void
    {
        $m = new ShardMove();
        $m->forceFill(['verify_first_at' => '1700000000']);
        $this->assertSame(1700000000, $m->verify_first_at);
    }

    public function test_15_get_all_contents_agrees_with_get_content(): void
    {
        SubscribeTemplate::setContent('tpl_a', 'AAA');
        SubscribeTemplate::setContent('tpl_b', 'BBB');
        $all = SubscribeTemplate::getAllContents();
        $this->assertSame(SubscribeTemplate::getContent('tpl_a'), $all['tpl_a']);
        $this->assertSame('BBB', $all['tpl_b']);
        SubscribeTemplate::setContent('tpl_a', 'NEW');
        $this->assertSame('NEW', SubscribeTemplate::getAllContents()['tpl_a']);
    }

    public function test_17_18_contract_guard_scope_and_resolve_server(): void
    {
        $src = file_get_contents(app_path('Models/SuzuEndpointContract.php'));
        $this->assertStringContainsString('query-builder mass update/delete does not fire', $src);
        $server = $this->makeServer();
        $c = new SuzuEndpointContract();
        $c->forceFill(['logical_node_id' => $server->id]);
        $this->assertSame($server->id, $c->resolveServer()?->id);
        $this->assertSame($server->id, $c->server()?->id);
    }

    public function test_19_ticket_message_alias_deprecated_not_removed(): void
    {
        $src = file_get_contents(app_path('Models/Ticket.php'));
        $this->assertStringContainsString('@deprecated Use messages()', $src);
        $t = new Ticket();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\HasMany::class, $t->messages());
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\HasMany::class, $t->message());
    }

    public function test_20_21_ticket_message_casts_and_orphan_bool(): void
    {
        $ticket = new Ticket();
        $ticket->forceFill(['user_id' => '5']);
        $m = new TicketMessage();
        $m->forceFill(['user_id' => 5, 'ticket_id' => 1]);
        $m->setRelation('ticket', $ticket);
        $this->assertTrue($m->is_from_user);
        $this->assertFalse($m->is_from_admin);
        $orphan = new TicketMessage();
        $orphan->forceFill(['user_id' => 5]);
        $orphan->setRelation('ticket', null);
        $this->assertFalse($orphan->is_from_user);
        $this->assertFalse($orphan->is_from_admin);
    }

    public function test_22_pending_check_fallback_upsert_and_main_path(): void
    {
        $m = new ReflectionMethod(TrafficPendingCheck::class, 'upsertOneFallback');
        $m->setAccessible(true);
        $m->invoke(null, 7, time());
        $this->assertSame(1, (int) DB::table('suzu_traffic_pending_checks')->where('user_id', 7)->value('version'));
        $m->invoke(null, 7, time());
        $this->assertSame(2, (int) DB::table('suzu_traffic_pending_checks')->where('user_id', 7)->value('version'));
        TrafficPendingCheck::recordForUsers([8]);
        TrafficPendingCheck::recordForUsers([8]);
        $this->assertSame(2, (int) DB::table('suzu_traffic_pending_checks')->where('user_id', 8)->value('version'));
        $src = file_get_contents(app_path('Models/TrafficPendingCheck.php'));
        $this->assertStringNotContainsString('->insertOrIgnore(', $src);
    }

    public function test_23_24_reset_log_sources_and_format_traffic(): void
    {
        $names = TrafficResetLog::getSourceNames();
        $this->assertArrayHasKey(TrafficResetLog::SOURCE_ORDER, $names);
        $this->assertArrayHasKey(TrafficResetLog::SOURCE_GIFT_CARD, $names);
        $log = new TrafficResetLog();
        $this->assertSame('1 KB', $log->formatTraffic(1024));
        $this->assertSame('0 B', $log->formatTraffic(0));
        $this->assertSame('1.5 KB', $log->formatTraffic(1536));
        foreach (['en-US', 'ru-RU', 'zh-CN', 'zh-TW'] as $loc) {
            $j = json_decode(file_get_contents(base_path("resources/lang/{$loc}.json")), true);
            $this->assertArrayHasKey('traffic_reset.source.order', $j, $loc);
            $this->assertArrayHasKey('traffic_reset.source.gift_card', $j, $loc);
        }
    }

    public function test_25_has_unlimited_traffic_follows_machine_region_flag(): void
    {
        // R6/F4: creating the user below walks the traffic-reset policy
        // gate via the user observer; reset the scoped Setting instance
        // first (it can latch a failed load from migration time, after
        // which the fail-closed gate reports the policy unavailable).
        $this->app->forgetScopedInstances();
        $plan = new Plan();
        $plan->forceFill(['name' => 'p', 'machine_region_required' => 1]);
        $plan->save();
        $u = new User();
        $u->forceFill(['email' => 'a@example.test', 'password' => 'x', 'plan_id' => $plan->id, 'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => \Illuminate\Support\Str::random(32)]);
        $u->save();
        $this->assertTrue($u->hasUnlimitedTraffic());
        $plan->forceFill(['machine_region_required' => 0])->save();
        $u->unsetRelation('plan');
        $this->assertFalse($u->hasUnlimitedTraffic());
    }

    public function test_26_plan_observer_continues_after_single_user_failure(): void
    {
        $plan = new Plan();
        $plan->forceFill(['name' => 'p2', 'reset_traffic_method' => 1]);
        $plan->save();
        $mk = function (string $email) use ($plan) {
            $u = new User();
            $u->forceFill(['email' => $email, 'password' => 'x', 'plan_id' => $plan->id, 'banned' => 0, 'expired_at' => null, 'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => \Illuminate\Support\Str::random(32)]);
            $u->save();
            return $u;
        };
        $bad = $mk('bad@example.test');
        $good = $mk('good@example.test');
        $stub = new class($bad->id) extends TrafficResetService {
            public function __construct(private int $badId) {}
            public function calculateNextResetTime(User $user): ?Carbon
            {
                if ($user->id === $this->badId) {
                    throw new \RuntimeException('boom');
                }
                return Carbon::createFromTimestamp(1893456000);
            }
        };
        app()->instance(TrafficResetService::class, $stub);
        $plan->forceFill(['reset_traffic_method' => 2]);
        $plan->save();
        (new PlanObserver())->updated($plan);
        $this->assertSame(1893456000, (int) $good->fresh()->next_reset_at);
    }

    public function test_27_server_observer_config_fields_include_connection_params(): void
    {
        $ref = new \ReflectionClass(ServerObserver::class);
        $fields = $ref->getConstant('CONFIG_FIELDS');
        $this->assertContains('host', $fields);
        $this->assertContains('port', $fields);
        $this->assertContains('password', $fields);
    }

    public function test_28_route_observer_uses_json_contains_query(): void
    {
        $src = file_get_contents(app_path('Observers/ServerRouteObserver.php'));
        $this->assertStringContainsString("whereJsonContains('route_ids'", $src);
        $this->assertStringNotContainsString("->get()->filter(", $src);
    }
}
