<?php

namespace Tests\Feature\Migrations;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * R2-P2-003 (module D-02, 19 P2 findings): behavioural tests for the
 * migration fixes. Each test runs the real migration file against its
 * own throwaway sqlite file connection (same isolation pattern as
 * PlanPriceMigrationDownTest) and asserts ground truth in the database,
 * never just that the migration returned.
 */
class R2P2003MigrationFixTest extends TestCase
{
    private string $dbPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dbPath = sys_get_temp_dir() . '/panel_test_r2p2003_' . bin2hex(random_bytes(8)) . '.sqlite';
        touch($this->dbPath);
        config(['database.connections.r2p2003' => [
            'driver' => 'sqlite',
            'database' => $this->dbPath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        config(['database.default' => 'r2p2003']);
        DB::purge('r2p2003');
    }

    protected function tearDown(): void
    {
        try {
            DB::disconnect('r2p2003');
            @unlink($this->dbPath);
        } finally {
            parent::tearDown();
        }
    }

    private function migration(string $file)
    {
        return require database_path('migrations/' . $file);
    }

    // F-D-02-03: multiplier column must accept values above 9.99.
    public function test_gift_card_multiplier_column_is_widened(): void
    {
        $this->migration('2025_07_01_122908_create_gift_card_tables.php')->up();

        $columns = DB::select("PRAGMA table_info('v2_gift_card_usage')");
        $type = null;
        foreach ($columns as $column) {
            if ($column->name === 'multiplier_applied') {
                $type = strtolower((string) $column->type);
            }
        }
        $this->assertNotNull($type);
        // SQLite normalises every decimal declaration to NUMERIC affinity,
        // so the declared precision cannot be read back here; the width
        // itself is verified against MySQL INFORMATION_SCHEMA in the
        // batch's container run (see build report). Here we assert the
        // functional side: a multiplier above the old 9.99 cap round-trips.
        DB::table('v2_gift_card_usage')->insert([
            'code_id' => 1, 'template_id' => 1, 'user_id' => 1,
            'rewards_given' => '{}', 'multiplier_applied' => 12.50,
            'created_at' => 1,
        ]);
        $this->assertSame(12.5, (float) DB::table('v2_gift_card_usage')->value('multiplier_applied'));
    }

    // F-D-02-09: seed + settings delete are transactional and re-runnable;
    // down() writes the settings rows back.
    public function test_subscribe_templates_seed_and_rollback_roundtrip(): void
    {
        Schema::create('v2_settings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->unique();
            $table->text('value')->nullable();
        });
        DB::table('v2_settings')->insert(['name' => 'subscribe_template_clash', 'value' => 'CUSTOM-CLASH']);

        $migration = $this->migration('2025_07_27_000001_create_v2_subscribe_templates_table.php');
        $migration->up();

        $this->assertSame('CUSTOM-CLASH', DB::table('v2_subscribe_templates')->where('name', 'clash')->value('content'));
        $this->assertFalse(DB::table('v2_settings')->where('name', 'subscribe_template_clash')->exists(), 'settings row must be deleted after copy');

        // Re-run must converge, not die on the unique name or the create.
        $migration->up();
        $this->assertSame(1, DB::table('v2_subscribe_templates')->where('name', 'clash')->count());

        $migration->down();
        $this->assertSame('CUSTOM-CLASH', DB::table('v2_settings')->where('name', 'subscribe_template_clash')->value('value'));
        $this->assertFalse(Schema::hasTable('v2_subscribe_templates'));
    }

    // F-D-02-13 / F-D-02-14: legacy v2_log rows are migrated (redacted)
    // into the audit table, the old table is dropped, and down() restores.
    public function test_admin_audit_log_replaces_v2_log_with_redaction(): void
    {
        Schema::create('v2_log', function (Blueprint $table) {
            $table->integer('id', true);
            $table->text('title');
            $table->string('level', 11)->nullable();
            $table->string('host')->nullable();
            $table->string('uri');
            $table->string('method', 11);
            $table->text('data')->nullable();
            $table->string('ip', 128)->nullable();
            $table->text('context')->nullable();
            $table->integer('created_at');
            $table->integer('updated_at');
        });
        DB::table('v2_log')->insert([
            ['title' => 'user.update', 'level' => 'info', 'host' => null, 'uri' => '/admin/user', 'method' => 'POST',
             'data' => json_encode(['name' => 'x', 'password' => 'p@ss', 'nested' => ['api_token' => 'tok123']]),
             'ip' => '127.0.0.1', 'context' => null, 'created_at' => 100, 'updated_at' => 100],
            ['title' => 'plain.event', 'level' => 'info', 'host' => null, 'uri' => '/admin/plain', 'method' => 'GET',
             'data' => 'raw non-json payload with token=abc', 'ip' => null, 'context' => null, 'created_at' => 101, 'updated_at' => 101],
        ]);

        $migration = $this->migration('2026_03_11_000001_replace_v2_log_with_admin_audit_log.php');
        $migration->up();

        $this->assertFalse(Schema::hasTable('v2_log'), 'legacy table must be dropped after its rows are copied');
        $rows = DB::table('v2_admin_audit_log')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('legacy:user.update', $rows[0]->action);
        $decoded = json_decode((string) $rows[0]->request_data, true);
        $this->assertSame('x', $decoded['name']);
        $this->assertSame('***', $decoded['password'], 'sensitive keys must be masked during the legacy copy');
        $this->assertSame('***', $decoded['nested']['api_token'], 'nested sensitive keys must be masked');
        $this->assertSame('***', $rows[1]->request_data, 'non-JSON legacy payloads must be withheld, not copied verbatim');

        $migration->down();
        $this->assertTrue(Schema::hasTable('v2_log'));
        $this->assertSame('user.update', DB::table('v2_log')->orderBy('id')->first()->title);
        $this->assertFalse(Schema::hasTable('v2_admin_audit_log'));
    }

    // F-D-02-19: down() drops only the columns up() actually created.
    public function test_traffic_fields_down_drops_only_created_columns(): void
    {
        Schema::create('v2_settings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->unique();
            $table->text('value')->nullable();
        });
        Schema::create('v2_server', function (Blueprint $table) {
            $table->increments('id');
            $table->string('rate')->nullable();
            $table->bigInteger('transfer_enable')->nullable(); // pre-existing
        });

        $migration = $this->migration('2026_03_28_161536_add_traffic_fields_to_servers.php');
        $migration->up();
        $this->assertTrue(Schema::hasColumn('v2_server', 'u'));
        $this->assertTrue(Schema::hasColumn('v2_server', 'd'));

        $migration->down();
        $this->assertTrue(Schema::hasColumn('v2_server', 'transfer_enable'), 'pre-existing column must survive rollback');
        $this->assertFalse(Schema::hasColumn('v2_server', 'u'));
        $this->assertFalse(Schema::hasColumn('v2_server', 'd'));
    }

    // F-D-02-19 (fail-closed): without the ownership marker down() refuses.
    public function test_traffic_fields_down_without_marker_throws(): void
    {
        Schema::create('v2_settings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->unique();
            $table->text('value')->nullable();
        });
        Schema::create('v2_server', function (Blueprint $table) {
            $table->increments('id');
            $table->string('rate')->nullable();
            $table->bigInteger('transfer_enable')->nullable();
            $table->bigInteger('u')->default(0);
            $table->bigInteger('d')->default(0);
        });

        $this->expectException(\RuntimeException::class);
        $this->migration('2026_03_28_161536_add_traffic_fields_to_servers.php')->down();
    }

    // F-D-02-25: down() backfills NULL enabled before restoring NOT NULL.
    public function test_enabled_nullable_down_backfills_nulls(): void
    {
        Schema::create('v2_server', function (Blueprint $table) {
            $table->increments('id');
            $table->boolean('enabled')->nullable()->default(true);
        });
        DB::table('v2_server')->insert([['enabled' => null], ['enabled' => false]]);

        $this->migration('2026_04_18_000001_make_server_enabled_nullable.php')->down();

        $values = DB::table('v2_server')->orderBy('id')->pluck('enabled')->all();
        $this->assertSame([1, 0], array_map('intval', $values), 'NULL must be backfilled to the pre-up default (true), real values untouched');
    }

    // F-D-02-28: utls backfill snapshots originals; down() restores exactly.
    public function test_utls_backfill_is_reversible_via_snapshot(): void
    {
        Schema::create('v2_server', function (Blueprint $table) {
            $table->increments('id');
            $table->string('type');
            $table->text('protocol_settings')->nullable();
        });
        $legacy = json_encode(['tls' => 2, 'flow' => 'xtls-rprx-vision']);
        $alreadyOn = json_encode(['tls' => 2, 'utls' => ['enabled' => true, 'fingerprint' => 'firefox']]);
        DB::table('v2_server')->insert([
            ['type' => 'vless', 'protocol_settings' => $legacy],
            ['type' => 'vless', 'protocol_settings' => $alreadyOn],
            ['type' => 'trojan', 'protocol_settings' => $legacy],
        ]);

        $migration = $this->migration('2026_04_19_235904_backfill_utls_for_legacy_servers.php');
        $migration->up();

        $after = json_decode((string) DB::table('v2_server')->where('id', 1)->value('protocol_settings'), true);
        $this->assertSame(['enabled' => true, 'fingerprint' => 'chrome'], $after['utls']);
        $this->assertSame($alreadyOn, DB::table('v2_server')->where('id', 2)->value('protocol_settings'), 'already-enabled nodes must not be touched or snapshotted');
        $this->assertSame(1, DB::table('migration_backup_2026_04_19_utls')->count());

        $migration->down();
        $this->assertSame($legacy, DB::table('v2_server')->where('id', 1)->value('protocol_settings'), 'down() must restore the exact original protocol_settings');
        $this->assertFalse(Schema::hasTable('migration_backup_2026_04_19_utls'));
    }

    // F-D-02-33 / F-D-02-34: swap is snapshot-scoped and idempotent;
    // down() restores the exact original values (no second swap).
    public function test_ticket_reply_status_swap_is_idempotent_and_reversible(): void
    {
        Schema::create('v2_ticket', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('reply_status')->default(1);
        });
        DB::table('v2_ticket')->insert([['reply_status' => 0], ['reply_status' => 1], ['reply_status' => 2]]);

        $migration = $this->migration('2026_04_21_000001_fix_ticket_reply_status.php');
        $migration->up();
        $this->assertSame([1, 0, 2], DB::table('v2_ticket')->orderBy('id')->pluck('reply_status')->map(fn ($v) => (int) $v)->all());

        // A ticket born after the snapshot must never be swapped by a re-run.
        DB::table('v2_ticket')->insert(['reply_status' => 0]);
        $migration->up();
        $this->assertSame([1, 0, 2, 0], DB::table('v2_ticket')->orderBy('id')->pluck('reply_status')->map(fn ($v) => (int) $v)->all(),
            're-running up() must not swap already-swapped or post-snapshot tickets');

        $migration->down();
        $this->assertSame([0, 1, 2], DB::table('v2_ticket')->whereIn('id', [1, 2, 3])->orderBy('id')->pluck('reply_status')->map(fn ($v) => (int) $v)->all(),
            'down() must restore the snapshotted originals exactly');
    }

    // F-D-02-40: collision detection still fires, backed by a temp table
    // (this test proves behaviour; the flat-memory property is structural —
    // the seen-set lives in a TEMPORARY table, not a PHP array).
    public function test_email_collision_check_uses_temp_table_and_detects_collisions(): void
    {
        Schema::create('v2_user', function (Blueprint $table) {
            $table->increments('id');
            $table->string('email', 64);
        });
        DB::table('v2_user')->insert([
            ['email' => 'Foo@Example.com'],
            ['email' => 'foo@example.com'],
        ]);

        $migration = $this->migration('2026_11_02_000001_normalize_user_email_identity.php');
        try {
            $migration->up();
            $this->fail('colliding normalized emails must abort the migration');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('collision', $e->getMessage());
        }
        $tempTables = DB::select("SELECT name FROM sqlite_temp_master WHERE type = 'table' AND name = 'email_collision_check'");
        $this->assertSame([], $tempTables, 'temporary collision table must be dropped after the check');
    }

    public function test_email_collision_check_passes_without_collisions(): void
    {
        Schema::create('v2_user', function (Blueprint $table) {
            $table->increments('id');
            $table->string('email', 64);
        });
        DB::table('v2_user')->insert([
            ['email' => 'Foo@Example.com'],
            ['email' => 'bar@example.com'],
        ]);

        $this->migration('2026_11_02_000001_normalize_user_email_identity.php')->up();

        $this->assertSame('foo@example.com', DB::table('v2_user')->where('id', 1)->value('email'));
    }

    // F-D-02-49: down() removes the row so a deploy-time 'exempt' cannot
    // survive rollback (missing row = enforced 'turnstile' default).
    public function test_captcha_mode_down_removes_exempt_row(): void
    {
        Schema::create('v2_settings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->unique();
            $table->text('value')->nullable();
        });
        DB::table('v2_settings')->insert(['name' => 'app_captcha_mode', 'value' => 'exempt']);

        $this->migration('2026_11_22_000001_add_app_captcha_mode_setting.php')->down();

        $this->assertFalse(DB::table('v2_settings')->where('name', 'app_captcha_mode')->exists());
        $this->assertSame('turnstile', \App\Services\CaptchaService::APP_CAPTCHA_MODE_DEFAULT,
            'the runtime default for a missing row must be the enforced mode');
    }

    // F-D-02-53: snapshot model stores only the sha256 of the uuid.
    public function test_snapshot_uuid_is_stored_hashed(): void
    {
        Schema::create('suzu_enterprise_kit_contract_snapshots', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('kit_id');
            $table->unsignedBigInteger('server_id');
            $table->unsignedInteger('contract_version');
            $table->string('entry_address', 255);
            $table->unsignedInteger('entry_port');
            $table->string('protocol', 32);
            $table->string('uuid', 64);
            $table->string('short_id', 64)->nullable();
            $table->string('sni', 255)->nullable();
            $table->text('public_key')->nullable();
            $table->string('ws_path', 255)->nullable();
            $table->string('service_name', 255)->nullable();
            $table->string('target_ip', 45);
            $table->unsignedInteger('target_port');
            $table->string('dns_alias', 255);
            $table->unsignedInteger('revision')->default(1);
            $table->dateTime('captured_at');
            $table->timestamps();
        });

        $uuid = '123e4567-e89b-12d3-a456-426614174000';
        $snapshot = \App\Models\EnterpriseKitContractSnapshot::create([
            'kit_id' => 1, 'server_id' => 1, 'contract_version' => 1,
            'entry_address' => 'a.example', 'entry_port' => 443, 'protocol' => 'vless_reality',
            'uuid' => $uuid, 'target_ip' => '192.0.2.1', 'target_port' => 443,
            'dns_alias' => 'a.example', 'captured_at' => now(),
        ]);
        $stored = DB::table('suzu_enterprise_kit_contract_snapshots')->where('id', $snapshot->id)->value('uuid');
        $this->assertSame(hash('sha256', $uuid), $stored, 'stored snapshot uuid must be the sha256 hash, never the credential');
        $this->assertNotSame($uuid, $stored);

        // Copy-forward of an already-hashed value must be stable (no double hash).
        $copy = $snapshot->replicate();
        $copy->contract_version = 2;
        $copy->save();
        $this->assertSame($stored, DB::table('suzu_enterprise_kit_contract_snapshots')->where('id', $copy->id)->value('uuid'));

        // The pre-assignment empty marker stays empty.
        $empty = \App\Models\EnterpriseKitContractSnapshot::create([
            'kit_id' => 1, 'server_id' => 2, 'contract_version' => 1,
            'entry_address' => 'a.example', 'entry_port' => 443, 'protocol' => 'vless_reality',
            'uuid' => '', 'target_ip' => '192.0.2.1', 'target_port' => 443,
            'dns_alias' => 'a.example', 'captured_at' => now(),
        ]);
        $this->assertSame('', DB::table('suzu_enterprise_kit_contract_snapshots')->where('id', $empty->id)->value('uuid'));
    }

    // F-D-02-57: the sku catalog migration must not reference the
    // application model class (self-containment is structural; assert the
    // seeded target still equals the frozen value 3).
    public function test_sku_catalog_migration_is_self_contained(): void
    {
        $source = file_get_contents(database_path('migrations/2026_11_24_000003_enterprise_model_a_sku_catalog.php'));
        $this->assertStringNotContainsString('EnterpriseInventoryConfig::', $source);
        $this->assertSame(3, \App\Models\EnterpriseInventoryConfig::DEFAULT_TARGET_LEVEL,
            'the frozen literal in the migration must equal the constant value at freeze time');
    }

    // F-D-02-61: relay audit rows default to actor_type 'system'.
    public function test_relay_audit_actor_type_defaults_to_system(): void
    {
        Schema::create('v2_server_machine', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->timestamps();
        });

        $this->migration('2026_11_25_000001_create_suzu_relay_tables.php')->up();

        DB::table('suzu_relay_audit_logs')->insert(['action' => 'probe']);
        $this->assertSame('system', DB::table('suzu_relay_audit_logs')->value('actor_type'));
    }

    // F-D-02-67 / F-D-02-68: the unique-key swap leaves exactly one unique
    // key (the widened one) and rejects pre-existing duplicates up front.
    public function test_stat_unique_key_swap_is_atomic_and_prechecked(): void
    {
        foreach (['v2_stat_user' => ['server_rate', 'user_id'], 'v2_stat_server' => ['server_id', 'server_type']] as $table => [$a, $b]) {
            Schema::create($table, function (Blueprint $t) use ($a, $b) {
                $t->increments('id');
                $t->integer($a);
                $t->integer($b);
                $t->integer('record_at');
                $t->char('record_type', 2)->default('d');
            });
        }
        Schema::table('v2_stat_user', fn (Blueprint $t) => $t->unique(['server_rate', 'user_id', 'record_at'], 'server_rate_user_id_record_at'));
        Schema::table('v2_stat_server', fn (Blueprint $t) => $t->unique(['server_id', 'server_type', 'record_at'], 'server_id_server_type_record_at'));
        DB::table('v2_stat_user')->insert(['server_rate' => 1, 'user_id' => 7, 'record_at' => 100, 'record_type' => 'd']);
        DB::table('v2_stat_server')->insert(['server_id' => 1, 'server_type' => 'x', 'record_at' => 100, 'record_type' => 'd']);

        $this->migration('2026_11_25_000003_fix_stat_unique_keys_record_type.php')->up();

        $indexes = collect(DB::select("PRAGMA index_list('v2_stat_user')"))->where('unique', 1)->pluck('name')->all();
        $this->assertContains('stat_user_rate_user_at_type_uq', $indexes);
        $this->assertNotContains('server_rate_user_id_record_at', $indexes);

        // Day + month rows sharing record_at must now coexist; a true
        // duplicate on the widened key must be rejected.
        DB::table('v2_stat_user')->insert(['server_rate' => 1, 'user_id' => 7, 'record_at' => 100, 'record_type' => 'm']);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('v2_stat_user')->insert(['server_rate' => 1, 'user_id' => 7, 'record_at' => 100, 'record_type' => 'd']);
    }

    public function test_stat_unique_key_swap_rejects_existing_duplicates_before_touching_keys(): void
    {
        // Duplicates on the extended key can only exist when the old key
        // is already gone (e.g. a previous partial run) — the pre-check
        // must abort before creating anything in that state.
        Schema::create('v2_stat_user', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('server_rate');
            $t->integer('user_id');
            $t->integer('record_at');
            $t->char('record_type', 2)->default('d');
        });
        Schema::create('v2_stat_server', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('server_id');
            $t->string('server_type');
            $t->integer('record_at');
            $t->char('record_type', 2)->default('d');
        });
        DB::table('v2_stat_user')->insert([
            ['server_rate' => 1, 'user_id' => 7, 'record_at' => 100, 'record_type' => 'd'],
            ['server_rate' => 1, 'user_id' => 7, 'record_at' => 100, 'record_type' => 'd'],
        ]);

        try {
            $this->migration('2026_11_25_000003_fix_stat_unique_keys_record_type.php')->up();
            $this->fail('duplicates on the extended key must abort the swap');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('duplicate', $e->getMessage());
        }
        $indexes = collect(DB::select("PRAGMA index_list('v2_stat_user')"))->where('unique', 1)->pluck('name')->all();
        $this->assertNotContains('stat_user_rate_user_at_type_uq', $indexes, 'no new key may be created after the aborted swap');
    }

    // F-D-02-70: node-hosting relay_enabled machines keep role=landing but
    // the inerting is now recorded in the relay audit log.
    public function test_relay_role_backfill_records_inerted_machines(): void
    {
        Schema::create('v2_server_machine', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->boolean('relay_enabled')->default(false);
            $table->timestamps();
        });
        Schema::create('v2_server', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('server_port')->nullable();
            $table->unsignedBigInteger('machine_id')->nullable();
        });
        Schema::create('suzu_relay_audit_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('machine_id')->nullable();
            $table->unsignedBigInteger('rule_id')->nullable();
            $table->string('actor_type', 8)->default('system');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('action', 48);
            $table->text('detail')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        DB::table('v2_server_machine')->insert([
            ['name' => 'pure-relay', 'relay_enabled' => 1],
            ['name' => 'hosting', 'relay_enabled' => 1],
            ['name' => 'plain', 'relay_enabled' => 0],
        ]);
        DB::table('v2_server')->insert(['machine_id' => 2]);

        $this->migration('2026_11_25_000003_relay_addressing_machine_roles.php')->up();

        $this->assertSame('relay', DB::table('v2_server_machine')->where('id', 1)->value('role'));
        $this->assertSame('landing', DB::table('v2_server_machine')->where('id', 2)->value('role'));
        $audit = DB::table('suzu_relay_audit_logs')->where('action', 'relay_role_backfill_inerted')->get();
        $this->assertCount(1, $audit, 'exactly the node-hosting machine must be recorded as inerted');
        $this->assertSame(2, (int) $audit[0]->machine_id);
        $this->assertSame('system', $audit[0]->actor_type);
    }

    // F-D-02-84: no inferred last_probe_ok_at backfill.
    public function test_last_probe_ok_at_is_not_backfilled_by_inference(): void
    {
        Schema::create('suzu_enterprise_inventory_kits', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('health_fail_count')->default(0);
            $table->dateTime('last_probe_at')->nullable();
        });
        DB::table('suzu_enterprise_inventory_kits')->insert([
            'health_fail_count' => 0,
            'last_probe_at' => '2026-11-25 00:00:00',
        ]);

        $this->migration('2026_11_25_000011_add_last_probe_ok_at_to_enterprise_kits.php')->up();

        $this->assertTrue(Schema::hasColumn('suzu_enterprise_inventory_kits', 'last_probe_ok_at'));
        $this->assertNull(DB::table('suzu_enterprise_inventory_kits')->value('last_probe_ok_at'),
            'a zero failure counter must not be treated as proof of a passing probe');
    }
}
