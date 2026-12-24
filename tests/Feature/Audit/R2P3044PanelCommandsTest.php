<?php

namespace Tests\Feature\Audit;

use App\Console\Commands\MigrateFromV2b;
use App\Console\Commands\OpsShow;
use App\Models\Order;
use App\Models\PoolLabel;
use App\Models\PoolParentDomain;
use App\Models\Setting;
use App\Models\User;
use App\Services\Payment\PaymentEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * R2-P3-044 (P-02 singles, 31 findings) regressions.
 * Each test names the finding it pins.
 */
class R2P3044PanelCommandsTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function makeUser(array $extra = []): int
    {
        $this->seq++;
        return (int) DB::table('v2_user')->insertGetId(array_merge([
            'email' => "p044-{$this->seq}@example.invalid",
            'password' => 'x',
            'uuid' => (string) Str::uuid(),
            'token' => substr(md5(uniqid('', true)), 0, 32),
            'plan_id' => null,
            'group_id' => null,
            'expired_at' => time() + 86400,
            'banned' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ], $extra));
    }

    // F-P-02-02: DDL application is idempotent (reflection on the
    // command's own applier, all statement shapes in the version maps).
    public function test_02_ddl_applier_is_idempotent(): void
    {
        $cmd = new MigrateFromV2b();
        $m = new \ReflectionMethod($cmd, 'applyIdempotent');
        $m->setAccessible(true);
        $apply = fn (string $sql) => $m->invoke($cmd, $sql);

        Schema::create('v2_p044_order', fn ($t) => $t->bigIncrements('id'));
        $this->assertTrue($apply('ALTER TABLE v2_p044_order ADD COLUMN surplus_order_ids TEXT NULL;'));
        $this->assertFalse($apply('ALTER TABLE v2_p044_order ADD COLUMN surplus_order_ids TEXT NULL;'));
        $this->assertTrue(Schema::hasColumn('v2_p044_order', 'surplus_order_ids'));

        $this->assertTrue($apply('CREATE TABLE `v2_foo` (`id` INT AUTO_INCREMENT PRIMARY KEY, `name` VARCHAR(255) NULL);'));
        $this->assertFalse($apply('CREATE TABLE `v2_foo` (`id` INT AUTO_INCREMENT PRIMARY KEY, `name` VARCHAR(255) NULL);'));

        $this->assertTrue($apply('ALTER TABLE v2_p044_order DROP COLUMN surplus_order_ids;'));
        $this->assertFalse($apply('ALTER TABLE v2_p044_order DROP COLUMN surplus_order_ids;'));

        Schema::create('v2_p044_stat_order', fn ($t) => $t->bigIncrements('id'));
        $this->assertTrue($apply('ALTER TABLE `v2_p044_stat_order` RENAME TO `v2_p044_stat`;'));
        $this->assertFalse($apply('ALTER TABLE `v2_p044_stat_order` RENAME TO `v2_p044_stat`;'));
        $this->assertTrue(Schema::hasTable('v2_p044_stat'));
    }

    // F-P-02-04: resync reports attempt/failure counts (no silent SUCCESS text).
    public function test_04_node_resync_prints_counts(): void
    {
        $exit = Artisan::call('suzu:node-resync');
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('attempted=0 failed=0', Artisan::output());
    }

    // F-P-02-05: unknown ws action refused before Workerman sees it.
    public function test_05_ws_server_rejects_unknown_action(): void
    {
        $exit = Artisan::call('ws-server', ['action' => 'bogus']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('invalid action', Artisan::output());
    }

    // F-P-02-06: default bind is loopback, not 0.0.0.0.
    public function test_06_ws_server_default_host_is_loopback(): void
    {
        $ref = new \ReflectionClass(\App\Console\Commands\NodeWebSocketServer::class);
        $signature = $ref->getProperty('signature')->getDefaultValue();
        $this->assertStringContainsString('--host=127.0.0.1', $signature);
        $this->assertStringNotContainsString('--host=0.0.0.0', $signature);
    }

    // F-P-02-09: a PHP candidate file is never executed by ops:publish.
    public function test_09_ops_publish_never_executes_php_candidate(): void
    {
        $dir = sys_get_temp_dir() . '/p044-' . uniqid();
        mkdir($dir);
        $marker = $dir . '/executed.txt';
        $php = $dir . '/candidate.php';
        file_put_contents($php, "<?php file_put_contents('{$marker}', 'x'); return ['version' => 1];");
        try {
            $exit = Artisan::call('ops:publish', ['--from' => $php]);
            $this->assertSame(1, $exit);
            $this->assertFileDoesNotExist($marker);
        } finally {
            @unlink($php);
            @rmdir($dir);
        }
    }

    // F-P-02-10: ops:show redaction unit.
    public function test_10_ops_show_redacts_credential_keys(): void
    {
        $cmd = new OpsShow();
        $m = new \ReflectionMethod($cmd, 'redactSecrets');
        $m->setAccessible(true);
        $out = $m->invoke($cmd, [
            'app_url' => 'https://example.invalid',
            'api_token' => 'should-not-print',
            'nested' => ['db_password' => 'should-not-print', 'site_name' => 'Suzu'],
        ]);
        $this->assertSame('***redacted***', $out['api_token']);
        $this->assertSame('***redacted***', $out['nested']['db_password']);
        $this->assertSame('Suzu', $out['nested']['site_name']);
        $this->assertSame('https://example.invalid', $out['app_url']);
    }

    // F-P-02-11/12/13: monthly report bucketing.
    public function test_11_12_13_monthly_report_buckets_and_manual_detail(): void
    {
        $month = date('Y-m');
        $paidAt = (int) strtotime($month . '-15 12:00:00');
        $mk = function (?string $callback, string $trade) use ($paidAt) {
            // Fill every NOT NULL column of v2_order generically, then
            // override the fields this finding cares about.
            $row = [];
            foreach (DB::select('PRAGMA table_info(v2_order)') as $col) {
                if ($col->notnull && $col->dflt_value === null && !$col->pk) {
                    $row[$col->name] = str_contains(strtolower($col->type), 'char') || str_contains(strtolower($col->type), 'text')
                        ? 'x' : 0;
                }
            }
            $row = array_merge($row, [
                'user_id' => $this->makeUser(), 'plan_id' => 1,
                'trade_no' => $trade, 'callback_no' => $callback,
                'status' => Order::STATUS_COMPLETED, 'paid_at' => $paidAt,
                'created_at' => $paidAt, 'updated_at' => $paidAt,
            ]);
            return (int) DB::table('v2_order')->insertGetId($row);
        };
        $event = function (int $orderId, ?string $verdict, $detail = null) {
            DB::table(PaymentEvents::TABLE)->insert([
                'verification_id' => (string) Str::uuid(), 'order_id' => $orderId,
                'source' => 'test', 'verdict' => $verdict, 'detail' => $detail,
                'raw_digest' => str_repeat('a', 64), 'verified_at' => time(),
                'created_at' => time(), 'updated_at' => time(),
            ]);
        };
        $o1 = $mk(null, 'T-WEIRD');
        $event($o1, 'SOMETHING_ELSE');
        $mk(null, 'T-NULLS');
        $mk('T-E3', 'T-E3');
        $o4 = $mk(null, 'T-MANUAL');
        $event($o4, 'MANUAL_PAID', null);

        $buffer = new BufferedOutput();
        $exit = Artisan::call('payment:monthly-report', ['YYYY-MM' => $month], $buffer);
        $out = $buffer->fetch();
        $this->assertSame(0, $exit, $out);
        $this->assertStringContainsString('VERIFIED,VERIFIED_FALLBACK_ATTEMPT,MANUAL_PAID,E3,UNKNOWN', $out);
        $this->assertStringContainsString('0,0,1,1,2', $out);
        $this->assertStringContainsString('T-MANUAL', $out);
    }

    // F-P-02-16: unknown breaker id is a clean FAILURE, not an exception.
    public function test_16_breaker_release_unknown_id_fails_cleanly(): void
    {
        $exit = Artisan::call('pool:breaker-release', ['id' => 999999, '--admin' => 1]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('no circuit breaker', Artisan::output());
    }

    // F-P-02-18: --size=0 refused, no cohort created.
    public function test_18_cohort_size_zero_refused(): void
    {
        $exit = Artisan::call('pool:cohort', ['--size' => 0]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--size must be >= 1', Artisan::output());
    }

    // F-P-02-21: labels export to an unwritable path fails cleanly.
    public function test_21_labels_export_write_failure_is_failure(): void
    {
        PoolParentDomain::create([
            'domain' => 'p044.example', 'tld' => 'example', 'registrar' => 'console',
            'dns_provider' => 'cloudflare', 'role' => PoolParentDomain::ROLE_IN_USE, 'enabled' => true,
        ]);
        $exit = Artisan::call('pool:labels-export', ['domain' => 'p044.example', 'file' => '/nonexistent-dir-p044/out.json']);
        $this->assertSame(1, $exit);
    }

    // F-P-02-22: import refs validates all rows before writing anything.
    public function test_22_labels_import_refs_validation_and_success(): void
    {
        $domain = PoolParentDomain::create([
            'domain' => 'p044.example', 'tld' => 'example', 'registrar' => 'console',
            'dns_provider' => 'cloudflare', 'role' => PoolParentDomain::ROLE_IN_USE, 'enabled' => true,
        ]);
        $label = PoolLabel::create([
            'label' => 'lblp044001', 'parent_domain_id' => $domain->id,
            'fqdn' => 'lblp044001.p044.example', 'state' => PoolLabel::STATE_RESERVE, 'minted_at' => now(),
        ]);
        $bad = tempnam(sys_get_temp_dir(), 'p044-refs-') . '.json';
        file_put_contents($bad, json_encode([
            ['fqdn' => 'lblp044001.p044.example', 'cf_record_id' => 'rec-good'],
            ['fqdn' => 'missing-record-id.example'],
        ]));
        $exit = Artisan::call('pool:labels-import-refs', ['file' => $bad]);
        $this->assertSame(1, $exit);
        $this->assertNull($label->fresh()->dns_record_ref, 'bad file must import nothing');

        $good = tempnam(sys_get_temp_dir(), 'p044-refs-') . '.json';
        file_put_contents($good, json_encode([
            ['fqdn' => 'lblp044001.p044.example', 'cf_record_id' => 'rec-good'],
        ]));
        $buffer = new BufferedOutput();
        $exit = Artisan::call('pool:labels-import-refs', ['file' => $good], $buffer);
        $this->assertSame(0, $exit, $buffer->fetch());
        $this->assertSame('cf:rec-good', $label->fresh()->dns_record_ref);
        $buffer2 = new BufferedOutput();
        Artisan::call('pool:labels-import-refs', ['file' => $good], $buffer2);
        $this->assertStringContainsString('refs_imported=1 of 1', $buffer2->fetch());
        @unlink($bad);
        @unlink($good);
    }

    // F-P-02-24: pool:mint records the console channel, not a test fingerprint.
    public function test_24_pool_mint_registrar_is_console(): void
    {
        config(['pool.dns.provider' => 'null']);
        $exit = Artisan::call('pool:mint', ['domain' => 'mint-p044.example', '--count' => 2]);
        $this->assertSame(0, $exit, Artisan::output());
        $domain = PoolParentDomain::where('domain', 'mint-p044.example')->first();
        $this->assertNotNull($domain);
        $this->assertSame('console', $domain->registrar);
    }

    // F-P-02-28: reset:password failures are exit codes, not abort(500).
    public function test_28_reset_password_unknown_email_and_success(): void
    {
        $exit = Artisan::call('reset:password', ['email' => 'nobody-p044@example.invalid']);
        $this->assertSame(1, $exit);

        $id = $this->makeUser(['email' => 'reset-p044@example.invalid']);
        $exit = Artisan::call('reset:password', ['email' => 'reset-p044@example.invalid', 'password' => 'secret123']);
        $this->assertSame(0, $exit, Artisan::output());
        $user = User::find($id);
        $this->assertTrue(password_verify('secret123', $user->password));
    }

    // F-P-02-29: --force wins over --fix-null, warning says so.
    public function test_29_reset_traffic_force_wins_over_fix_null(): void
    {
        $buffer = new BufferedOutput();
        $exit = Artisan::call('reset:traffic', ['--fix-null' => true, '--force' => true], $buffer);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('--force 优先', $buffer->fetch());
    }

    // F-P-02-32: reset:user output never contains a full email address.
    public function test_32_reset_user_masks_emails(): void
    {
        $this->makeUser(['email' => 'alice-p044@example.invalid']);
        $this->makeUser(['email' => 'bob-p044@example.invalid']);
        $this->artisan('reset:user')
            ->expectsConfirmation('确定要重置所有用户安全信息吗？', 'yes')
            ->expectsOutputToContain('a***@example.invalid')
            ->doesntExpectOutputToContain('alice-p044@example.invalid')
            ->doesntExpectOutputToContain('bob-p044@example.invalid')
            ->assertExitCode(0);
    }

    // F-P-02-34: shard:activate refuses without an explicit actor.
    public function test_34_shard_activate_requires_actor(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'p044-lines-');
        file_put_contents($file, '');
        try {
            $exit = Artisan::call('shard:activate', [
                '--line-ids-file' => $file, '--confirm-writes-paused' => true,
            ]);
            $this->assertSame(1, $exit);
            $this->assertStringContainsString('--actor', Artisan::output());
        } finally {
            @unlink($file);
        }
    }

    // F-P-02-40: calibrate --apply refuses without an explicit actor.
    public function test_40_calibrate_apply_requires_actor(): void
    {
        $exit = Artisan::call('shard:calibrate-capacity', ['shard' => 1, '--apply' => true]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--actor', Artisan::output());
    }

    // F-P-02-42: shard:compare capture still produces a snapshot.
    public function test_42_shard_compare_capture_works(): void
    {
        $this->makeUser();
        $file = tempnam(sys_get_temp_dir(), 'p044-baseline-') . '.json';
        $exit = Artisan::call('shard:compare', ['action' => 'capture', '--baseline' => $file]);
        $this->assertSame(0, $exit, Artisan::output());
        $payload = json_decode((string) file_get_contents($file), true);
        $this->assertCount(1, $payload['users']);
        @unlink($file);
    }

    // F-P-02-26/33/37: structural residue checks.
    public function test_26_33_37_structural_residue(): void
    {
        $resetLog = file_get_contents(app_path('Console/Commands/ResetLog.php'));
        $this->assertStringNotContainsString('protected $builder', $resetLog);
        $this->assertStringNotContainsString('\\Illuminate\\Support\\Facades\\Schema', $resetLog);
        $this->assertStringNotContainsString('\\Illuminate\\Support\\Facades\\DB', $resetLog);
        $this->assertStringContainsString('TrafficBatchGuard::PROCESSOR_INBOX', $resetLog);

        $resetPassword = file_get_contents(app_path('Console/Commands/ResetPassword.php'));
        $this->assertStringNotContainsString('protected $builder', $resetPassword);
        $this->assertStringNotContainsString('abort(500', $resetPassword);

        $resetUser = file_get_contents(app_path('Console/Commands/ResetUser.php'));
        $this->assertStringNotContainsString('App\\Models\\Plan', $resetUser);
        $this->assertStringNotContainsString('App\\Utils\\Helper', $resetUser);
        $this->assertStringNotContainsString("ini_set('memory_limit', -1)", $resetUser);
        $this->assertStringNotContainsString('User::all()', $resetUser);
        $this->assertStringContainsString('lazyById', $resetUser);

        // F-P-02-03: the stale comment that contradicted the branch is
        // gone; the comment now matches the skip-if-exists semantics.
        $migrate = file_get_contents(app_path('Console/Commands/MigrateFromV2b.php'));
        $this->assertStringNotContainsString('如果记录不存在，则插入' . "\n            if (\$existingSetting)", $migrate);
        $this->assertStringContainsString('记录已存在则跳过；不存在才插入', $migrate);

        $backfill = file_get_contents(app_path('Console/Commands/ShardBackfill.php'));
        $this->assertStringNotContainsString('server 15', $backfill);
        $this->assertStringContainsString('ENTERPRISE_PLAN_IDS', $backfill);
    }
}
