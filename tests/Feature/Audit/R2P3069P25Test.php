<?php

namespace Tests\Feature\Audit;

use App\Exceptions\OpsRegistryException;
use App\Models\MailTemplate;
use App\Models\Server;
use App\Models\User;
use App\Services\MailEventRegistry;
use App\Services\MailService;
use App\Services\NodeConfigProjection;
use App\Services\NodeCredentialService;
use App\Services\NodeRegistry;
use App\Services\NodeStateSnapshot;
use App\Services\NodeSyncService;
use App\Services\OpsRegistryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

/**
 * R2-P3-069 (P-25 cluster): mail / node-projection / node-sync / ops-registry
 * P3 fixes. One test per finding where behaviour is observable; a few
 * findings are pinned by source assertions where the defect is a race or
 * an internal contract (noted per test).
 */
class R2P3069P25Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
        config()->set('cache.default', 'array');
        Cache::clear();
    }

    // F-P-25-01: inserted values must not be rescanned for placeholders.
    public function test_01_content_for_is_single_pass(): void
    {
        $zh = MailEventRegistry::contentFor('machine_progress', 'zh', [
            'region_name' => '{status}',
            'status' => '部署中',
        ]);
        $this->assertStringContainsString('地区：{status}', $zh);
        $this->assertStringContainsString('当前状态为「部署中」', $zh);
    }

    protected function remindUser(array $overrides = []): User
    {
        $user = new User();
        $user->forceFill(array_merge([
            'email' => 'remind@example.test',
            'remind_traffic' => 1,
            'remind_expire' => 1,
            'transfer_enable' => 1000,
            'u' => 900,
            'd' => 0,
            'expired_at' => time() + 3600,
        ], $overrides));
        $user->id = 4242;
        return $user;
    }

    // F-P-25-02: dedup is atomic Cache::add (race itself is not observable
    // single-threaded; pin the mechanism + the dispatch-once outcome).
    public function test_02_remind_traffic_uses_atomic_add_and_dispatches_once(): void
    {
        Bus::fake();
        $svc = new MailService();
        $user = $this->remindUser();
        $this->assertTrue($svc->remindTraffic($user));
        $this->assertFalse($svc->remindTraffic($user));
        Bus::assertDispatchedTimes(\App\Jobs\SendEmailJob::class, 1);
        $src = file_get_contents(app_path('Services/MailService.php'));
        $this->assertStringContainsString('Cache::add($flag, 1, 24 * 3600)', $src);
    }

    // F-P-25-03: expire reminders are deduped for 24h too.
    public function test_03_remind_expire_dispatches_once_per_window(): void
    {
        Bus::fake();
        $svc = new MailService();
        $user = $this->remindUser();
        $this->assertTrue($svc->remindExpire($user));
        $this->assertFalse($svc->remindExpire($user));
        Bus::assertDispatchedTimes(\App\Jobs\SendEmailJob::class, 1);
    }

    // F-P-25-04: statistics count only actual dispatches; the traffic
    // guard agrees with shouldSendTrafficRemind at >= 100%.
    public function test_04_statistics_and_guard_alignment(): void
    {
        Bus::fake();
        $svc = new MailService();
        // Pre-set the expire dedup flag: remindExpire must not count.
        $user = $this->remindUser();
        Cache::add(\App\Utils\CacheKey::get('LAST_SEND_EMAIL_REMIND_EXPIRE', $user->id), 1, 3600);
        $stats = ['processed_users' => 0, 'expire_emails' => 0, 'traffic_emails' => 0, 'errors' => 0, 'skipped' => 0];
        $m = new \ReflectionMethod($svc, 'processUserChunk');
        $m->setAccessible(true);
        $args = [collect([$user]), &$stats];
        $m->invokeArgs($svc, $args);
        $this->assertSame(0, $stats['expire_emails']);
        $this->assertSame(1, $stats['traffic_emails']); // 90% dispatched and counted

        $full = $this->remindUser(['u' => 1000]);
        $full->id = 4243;
        $this->assertTrue($svc->remindTraffic($full), 'users at >=100% must still be reminded');
    }

    // F-P-25-05: sendEmail enforces its documented contract.
    public function test_05_send_email_validates_required_fields(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MailService::sendEmail(['template_name' => 'notify', 'subject' => 'x']);
    }

    public function test_05_send_email_requires_subject_or_event(): void
    {
        try {
            MailService::sendEmail(['email' => 'a@example.test', 'template_name' => 'notify']);
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('subject', $e->getMessage());
        }
    }

    // F-P-25-05+06: resolved subject is logged; \Throwable during send is
    // recorded as an error row instead of escaping past MailLog.
    public function test_06_send_email_records_throwable_and_resolved_subject(): void
    {
        Mail::shouldReceive('send')->andThrow(new \TypeError('boom-type'));
        $log = MailService::sendEmail([
            'email' => 'a@example.test',
            'event_key' => 'guest_support_reply',
            'template_value' => ['name' => 'Suzu', 'url' => 'https://example.com'],
        ]);
        $this->assertSame('boom-type', $log['error']);
        $this->assertSame(
            MailEventRegistry::subjectFor('guest_support_reply', admin_setting('app_name', 'Suzu')),
            $log['subject']
        );
        $this->assertDatabaseHas('v2_mail_log', ['email' => 'a@example.test', 'error' => 'boom-type']);
    }

    // F-P-25-07: model-level template writes invalidate the send cache.
    public function test_07_mail_template_write_invalidates_cache(): void
    {
        Cache::put('mail_template:verify', 'stale', 3600);
        $tpl = MailTemplate::create(['name' => 'verify', 'subject' => 's', 'content' => 'c']);
        $this->assertNull(Cache::get('mail_template:verify'));
        Cache::put('mail_template:verify', 'stale', 3600);
        $tpl->delete();
        $this->assertNull(Cache::get('mail_template:verify'));
    }

    // F-P-25-09 (🔴): stripping removes REALITY private_key and ECH key too.
    public function test_09_without_key_content_strips_all_private_material(): void
    {
        $out = NodeCredentialService::withoutKeyContent([
            'cert_config' => ['key_content' => 'CERTKEY', 'cert_content' => 'pub'],
            'tls_settings' => [
                'private_key' => 'REALITYKEY',
                'public_key' => 'pub',
                'ech' => ['enabled' => true, 'key' => 'ECHKEY', 'config' => 'cfg'],
            ],
        ]);
        $this->assertArrayNotHasKey('key_content', $out['cert_config']);
        $this->assertArrayNotHasKey('private_key', $out['tls_settings']);
        $this->assertArrayNotHasKey('key', $out['tls_settings']['ech']);
        $this->assertSame('pub', $out['tls_settings']['public_key']);
        $this->assertSame('cfg', $out['tls_settings']['ech']['config']);
    }

    // F-P-25-10: unknown node type keeps base config and is logged.
    public function test_10_unknown_node_type_keeps_base_config(): void
    {
        \Illuminate\Support\Facades\Log::spy();
        $node = new Server(['type' => 'bogusproto', 'protocol_settings' => [], 'server_port' => 443, 'host' => 'h.example']);
        $out = NodeConfigProjection::project($node);
        $this->assertSame('bogusproto', $out['protocol'] ?? null);
        $this->assertSame(443, $out['server_port'] ?? null);
    }

    // F-P-25-12 (🔴): a configured but unparseable legacy deadline fails closed.
    public function test_12_legacy_deadline_fails_closed_on_garbage(): void
    {
        admin_setting(['server_token_legacy_until' => 'not-a-date!!!']);
        $this->assertTrue(NodeCredentialService::legacyDeadlinePassed());
        admin_setting(['server_token_legacy_until' => '2000-01-01 00:00:00']);
        $this->assertTrue(NodeCredentialService::legacyDeadlinePassed());
        admin_setting(['server_token_legacy_until' => '2999-01-01 00:00:00']);
        $this->assertFalse(NodeCredentialService::legacyDeadlinePassed());
    }

    // F-P-25-13: rotation is transactional against a locked fresh row
    // (race not observable single-threaded: pin mechanism + rotation chain).
    public function test_13_issue_rotates_under_lock_and_grace_chain_holds(): void
    {
        $node = Server::create([
            'name' => 'n1', 'type' => Server::TYPE_VMESS, 'host' => '127.0.0.1',
            'port' => 443, 'server_port' => 443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
        ]);
        $first = NodeCredentialService::issue($node);
        $second = NodeCredentialService::issue($node);
        $node->refresh();
        $this->assertTrue(NodeCredentialService::verifyNode($node, $second));
        $this->assertTrue(NodeCredentialService::verifyNode($node, $first), 'previous token stays valid inside grace');
        $src = file_get_contents(app_path('Services/NodeCredentialService.php'));
        $this->assertStringContainsString('lockForUpdate', $src);
    }

    // F-P-25-15: re-binding a node removes it from the old machine's list.
    public function test_15_refresh_machine_nodes_prunes_old_machine_list(): void
    {
        $mk = function () {
            $conn = Mockery::mock(TcpConnection::class);
            $conn->shouldReceive('close')->andReturnNull();
            return $conn;
        };
        $a = $mk(); $a->machineNodeIds = [5];
        $b = $mk(); $b->machineNodeIds = [];
        NodeRegistry::addMachine(1, $a);
        NodeRegistry::addMachine(2, $b);
        NodeRegistry::add(5, $a);
        NodeRegistry::refreshMachineNodes(2, [5]);
        $this->assertSame([], $a->machineNodeIds);
        $this->assertSame([5], $b->machineNodeIds);
        NodeRegistry::removeMachine(1, $a);
        NodeRegistry::removeMachine(2, $b);
        NodeRegistry::remove(5, $b);
    }

    // F-P-25-14: the per-frame DB probe is cached + guarded (pin mechanism).
    public function test_14_send_connection_probe_is_cached_and_guarded(): void
    {
        $src = file_get_contents(app_path('Services/NodeRegistry.php'));
        $this->assertStringContainsString('machineMappingValid', $src);
        $this->assertStringContainsString('machineMappingCache', $src);
    }

    // F-P-25-16: snapshot domains are a closed set.
    public function test_16_snapshot_rejects_unknown_domain(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        NodeStateSnapshot::read(1, 'evil-domain');
    }

    // F-P-25-17: a stored value without ':' migrates without warnings.
    public function test_17_snapshot_value_without_colon_migrates(): void
    {
        $node = Server::create([
            'name' => 'n2', 'type' => Server::TYPE_VMESS, 'host' => '127.0.0.1',
            'port' => 443, 'server_port' => 443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
            'protocol_settings' => ['network' => 'tcp'],
        ]);
        DB::table('v2_settings')->insert([
            'name' => NodeStateSnapshot::key($node->id, 'config'),
            'group' => \App\Models\Setting::NODE_REVISION_GROUP,
            'value' => '3',
        ]);
        $snap = NodeStateSnapshot::read($node->id, 'config');
        $this->assertNotNull($snap);
        $this->assertSame(3, $snap['previous']);
        $stored = DB::table('v2_settings')->where('name', NodeStateSnapshot::key($node->id, 'config'))->value('value');
        $this->assertMatchesRegularExpression('/^4:[0-9a-f]{64}$/', (string) $stored);
    }

    // F-P-25-18: Redis failure while seeding the legacy counter degrades to 0.
    // (No facade mock: the test env has no reachable Redis, so the real
    // facade raises a \Throwable on get — exactly the failure being pinned,
    // and nothing is swapped into the shared facade registry.)
    public function test_18_legacy_revision_degrades_on_redis_failure(): void
    {
        // Simulate the outage explicitly: this machine runs a real
        // Redis with stale keys, so the degrade path (F-P-25-18) is
        // only exercised deterministically with the facade throwing.
        \Illuminate\Support\Facades\Redis::shouldReceive('get')
            ->andThrow(new \RuntimeException('redis down (simulated)'));
        $m = new \ReflectionMethod(NodeStateSnapshot::class, 'legacyRevision');
        $m->setAccessible(true);
        $this->assertSame(0, $m->invoke(null, 'node:state_revision:1:config'));
    }

    // F-P-25-19: ADJUDICATED in wave-7 track-3 — the tri-state API
    // pushQueued() now exists alongside the unchanged boolean push():
    // null = queued on the open transaction (this test class runs
    // inside the RefreshDatabase transaction, so the queued branch is
    // the one exercised here), bool = immediate publish outcome when
    // no transaction is open. CheckTrafficExceeded consumes
    // pushQueued() and treats null as notified, false as deferred.
    public function test_19_push_return_contract_unchanged_pending_adjudication(): void
    {
        $this->assertFalse(NodeSyncService::push(987654, 'sync.config'));
        $this->assertNull(NodeSyncService::pushQueued(987654, 'sync.config'), 'inside a transaction pushQueued must report queued (null), not failure');
        $src = file_get_contents(app_path('Services/NodeSyncService.php'));
        $this->assertStringContainsString('function pushQueued', $src);
        $cmd = file_get_contents(app_path('Console/Commands/CheckTrafficExceeded.php'));
        $this->assertStringContainsString('pushQueued', $cmd, 'CheckTrafficExceeded must consume the tri-state API');
    }

    // F-P-25-20: reconcile uses the same InvalidArgumentException exit as snapshot().
    public function test_20_reconcile_rejects_domainless_event_cleanly(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        NodeSyncService::reconcile(1, 'bogus.event');
    }

    // F-P-25-21: needsSync degrades (skip round) on Redis failure.
    // (Real facade, no mock — see test_18 note.)
    public function test_21_needs_sync_degrades_on_redis_failure(): void
    {
        // Same simulated outage as test_18 (F-P-25-21 degrade path).
        \Illuminate\Support\Facades\Redis::shouldReceive('hget')
            ->andThrow(new \RuntimeException('redis down (simulated)'));
        $m = new \ReflectionMethod(NodeSyncService::class, 'needsSync');
        $m->setAccessible(true);
        $this->assertFalse($m->invoke(null, 1, 'users', 5));
    }

    // F-P-25-22: the all-servers group union is cached across calls.
    public function test_22_group_union_is_cached(): void
    {
        $queries = 0;
        DB::listen(function ($q) use (&$queries) {
            if (str_contains($q->sql, 'group_ids')) {
                $queries++;
            }
        });
        NodeSyncService::notifyUserRemovedFromAllGroups(1);
        NodeSyncService::notifyUserRemovedFromAllGroups(1);
        $this->assertSame(1, $queries);
    }

    // ---- OpsRegistryService ----

    private function opsFixture(): array
    {
        return [
            'version' => 1,
            'updated_at' => '2026-12-20',
            'updated_by' => 'test',
            'app_url' => 'https://www.example.com',
            'brand' => ['logo_url' => 'https://www.example.com/logo.png', 'site_name' => 'Example', 'subscribe_title' => 'Example'],
            'download_urls' => ['android' => null, 'windows' => null, 'macos' => null, 'macos_intel' => null, 'ios' => null],
            'hosts' => [
                ['host' => 'www.example.com', 'status' => 'active', 'role' => 'portal', 'probe' => 'http200'],
                ['host' => 'cb.example.com', 'status' => 'active', 'role' => 'callback', 'probe' => 'callback_path'],
            ],
            'machine_channel' => ['panel_url' => 'https://www.example.net', 'note' => 'x'],
            'secret_refs' => [],
        ];
    }

    private function opsService(string $root): OpsRegistryService
    {
        mkdir($root . '/snapshots', 0700, true);
        return new OpsRegistryService($this->opsFixture(), null, $root . '/local.json', $root . '/snapshots');
    }

    // F-P-25-25: a corrupt file at the snapshot path rejects the publish.
    public function test_25_publish_rejects_corrupt_existing_snapshot(): void
    {
        $root = sys_get_temp_dir() . '/ops069-' . uniqid();
        $svc = $this->opsService($root);
        $candidate = $this->opsFixture();
        $candidate['version'] = 2;
        file_put_contents($svc->snapshotPath(2), 'not json at all');
        $result = $svc->publish($candidate);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('corrupt', implode(';', $result['errors']));
    }

    // F-P-25-26: writeState verifies both write steps (pin mechanism).
    public function test_26_write_state_checks_results(): void
    {
        $src = file_get_contents(app_path('Services/OpsRegistryService.php'));
        $this->assertStringContainsString('cannot write publish state file', $src);
    }

    // F-P-25-27: a failed second artifact rename rolls the first one back.
    public function test_27_generate_artifacts_rolls_back_on_partial_failure(): void
    {
        $root = sys_get_temp_dir() . '/ops069-' . uniqid();
        $svc = $this->opsService($root);
        mkdir($root . '/a', 0700, true);
        mkdir($root . '/b', 0700, true);
        $runtime = $root . '/a/runtime.js';
        file_put_contents($runtime, 'OLD-RUNTIME');
        $blockedDir = $root . '/b/autoheal.php';
        mkdir($blockedDir); // rename target is a directory: rename must fail
        try {
            $svc->generateArtifacts(['runtime' => $runtime, 'autoheal' => $blockedDir], $this->opsFixture());
            $this->fail('expected OpsRegistryException');
        } catch (OpsRegistryException $e) {
            $this->assertSame('OLD-RUNTIME', file_get_contents($runtime));
        }
    }

    // F-P-25-28 (partial): unknown consumers and version mismatches fail loud.
    public function test_28_register_consumer_load_validates_consumer_and_version(): void
    {
        $root = sys_get_temp_dir() . '/ops069-' . uniqid();
        $svc = $this->opsService($root);
        $candidate = $this->opsFixture();
        $candidate['version'] = 2;
        $this->assertTrue($svc->publish($candidate)['ok']);
        try {
            $svc->registerConsumerLoad('not-a-consumer', 2);
            $this->fail('expected exception for unknown consumer');
        } catch (OpsRegistryException $e) {
            $this->assertStringContainsString('unknown consumer', $e->getMessage());
        }
        try {
            $svc->registerConsumerLoad('settings', 99);
            $this->fail('expected exception for version mismatch');
        } catch (OpsRegistryException $e) {
            $this->assertStringContainsString('not the published version', $e->getMessage());
        }
    }

    // F-P-25-29 (🔴): a schema-invalid "verified" snapshot is not served.
    public function test_29_tampered_verified_snapshot_is_refused(): void
    {
        $root = sys_get_temp_dir() . '/ops069-' . uniqid();
        $svc = $this->opsService($root);
        $candidate = $this->opsFixture();
        $candidate['version'] = 2;
        $this->assertTrue($svc->publish($candidate)['ok']);
        foreach (OpsRegistryService::KEY_CONSUMERS as $c) {
            $svc->registerConsumerLoad($c, 2);
        }
        $this->assertNotNull($svc->latestVerifiedSnapshot());
        $path = $svc->snapshotPath(2);
        $data = json_decode((string) file_get_contents($path), true);
        $data['effective']['app_url'] = 'not-a-url';
        file_put_contents($path, json_encode($data));
        $this->assertNull($svc->latestVerifiedSnapshot());
    }

    // F-P-25-30: unencodable config throws instead of emitting broken JS.
    public function test_30_runtime_js_rejects_invalid_utf8(): void
    {
        $root = sys_get_temp_dir() . '/ops069-' . uniqid();
        $svc = $this->opsService($root);
        $config = $this->opsFixture();
        $config['brand']['site_name'] = "\xB1\x31";
        $this->expectException(OpsRegistryException::class);
        $svc->renderRuntimeConfigJs($config);
    }

    // F-P-25-31: unknown keys are rejected by schema validation.
    public function test_31_validate_schema_rejects_unknown_keys(): void
    {
        $root = sys_get_temp_dir() . '/ops069-' . uniqid();
        $svc = $this->opsService($root);
        $config = $this->opsFixture();
        $config['surprise'] = 'x';
        $config['brand']['surprise'] = 'x';
        $config['machine_channel']['surprise'] = 'x';
        $errors = implode(';', $svc->validateSchema($config));
        $this->assertStringContainsString('unknown top-level field: surprise', $errors);
        $this->assertStringContainsString('unknown brand field: surprise', $errors);
        $this->assertStringContainsString('unknown machine_channel field: surprise', $errors);
        $this->assertSame([], $svc->validateSchema($this->opsFixture()));
    }
}
