<?php

namespace Tests\Feature\Migrations;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * R2-P2-002 (module D-01) regression coverage.
 *
 * Isolation pattern follows PlanPriceMigrationDownTest: each functional
 * test runs against its own throwaway sqlite file connection so the
 * shared test schema is never touched.
 */
class R2P2002D01FixTest extends TestCase
{
    private string $dbPath;
    private string $conn = 'r2p2002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = sys_get_temp_dir() . '/panel_test_r2p2002_' . bin2hex(random_bytes(8)) . '.sqlite';
        touch($this->dbPath);
        config(['database.connections.' . $this->conn => [
            'driver' => 'sqlite',
            'database' => $this->dbPath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        config(['database.default' => $this->conn]);
        DB::purge($this->conn);
    }

    protected function tearDown(): void
    {
        try {
            DB::disconnect($this->conn);
            @unlink($this->dbPath);
        } finally {
            parent::tearDown();
        }
    }

    private static array $migrationCache = [];

    private function migration(string $name)
    {
        if (isset(self::$migrationCache[$name])) {
            return self::$migrationCache[$name];
        }
        // Old-style named-class migrations: requiring the file only
        // declares the class, and it may already be declared by the
        // migrator or another test in the same process.
        $named = [
            '2023_09_14_013244_add_column_alpn_to_server_hysteria_table' => \AddColumnAlpnToServerHysteriaTable::class,
            '2025_06_21_000001_optimize_v2_settings_table' => \OptimizeV2SettingsTable::class,
            '2025_06_21_000003_add_traffic_reset_fields_to_users' => \AddTrafficResetFieldsToUsers::class,
        ];
        if (isset($named[$name])) {
            if (!class_exists($named[$name], false)) {
                require database_path("migrations/{$name}.php");
            }
            return self::$migrationCache[$name] = new $named[$name]();
        }
        $result = require database_path("migrations/{$name}.php");
        return self::$migrationCache[$name] = $result;
    }

    // ---------- F-D-01-02 / F-D-01-03: grants SQL (static, parsed) ----------

    public function test_grants_revoke_delete_covers_every_runtime_autoheal_table(): void
    {
        $sql = file_get_contents(database_path('autoheal-p09-grants.sql'));

        // Tables runtime is granted anything on (section 1/2 grants).
        preg_match_all("/GRANT [^;]+?ON `__PANEL_DB__`\.`(autoheal_[a-z_]+)`\s*\n?\s*TO 'autoheal_runtime'/", $sql, $m);
        $runtimeTables = array_values(array_unique($m[1]));
        $this->assertNotEmpty($runtimeTables);

        preg_match_all("/REVOKE DELETE ON `__PANEL_DB__`\.`(autoheal_[a-z_]+)` FROM 'autoheal_runtime'/", $sql, $r);
        $revoked = array_values(array_unique($r[1]));

        foreach ($runtimeTables as $table) {
            $this->assertContains($table, $revoked, "runtime DELETE on {$table} is not revoked (F-D-01-02)");
        }
        foreach (['autoheal_observations', 'autoheal_external_events', 'autoheal_evaluations', 'autoheal_shadow_audit', 'autoheal_corrections'] as $table) {
            $this->assertContains($table, $revoked);
        }
    }

    public function test_grants_maintenance_has_no_insert_update_on_registry_tables(): void
    {
        $sql = file_get_contents(database_path('autoheal-p09-grants.sql'));
        foreach (['autoheal_objects', 'autoheal_object_edges'] as $table) {
            $this->assertMatchesRegularExpression(
                "/GRANT SELECT, DELETE ON `__PANEL_DB__`\.`{$table}`\s*\n?\s*TO 'autoheal_maintenance'/",
                $sql,
                "maintenance must hold SELECT, DELETE only on {$table} (F-D-01-03)"
            );
            $this->assertDoesNotMatchRegularExpression(
                "/GRANT [^;]*?(INSERT|UPDATE)[^;]*?ON `__PANEL_DB__`\.`{$table}`\s*\n?\s*TO 'autoheal_maintenance'/",
                $sql,
                "maintenance must not hold INSERT/UPDATE on {$table} (F-D-01-03)"
            );
        }
        // deleteWhere() audit insert on the maintenance connection stays possible.
        $this->assertMatchesRegularExpression(
            "/GRANT SELECT, INSERT ON `__PANEL_DB__`\.`autoheal_shadow_audit`\s*\n?\s*TO 'autoheal_maintenance'/",
            $sql
        );
    }

    // ---------- F-D-01-06: UserFactory against the real v2_user shape ----------

    public function test_user_factory_creates_user_with_only_real_v2_user_columns(): void
    {
        Schema::create('v2_user', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('email', 64)->unique();
            $table->string('password', 255);
            $table->string('uuid', 36);
            $table->char('token', 32);
            $table->integer('balance')->default(0);
            // Columns added by later migrations that model hooks touch.
            $table->integer('next_reset_at')->nullable();
            $table->integer('last_reset_at')->nullable();
            $table->integer('reset_count')->default(0);
            $table->integer('created_at')->nullable();
            $table->integer('updated_at')->nullable();
        });

        $user = User::factory()->create();

        $this->assertNotNull($user->id);
        $row = DB::table('v2_user')->where('id', $user->id)->first();
        $this->assertSame($user->email, $row->email);
        $this->assertSame(36, strlen($row->uuid));
        $this->assertSame(32, strlen($row->token));
        $columns = Schema::getColumnListing('v2_user');
        $this->assertNotContains('name', $columns);
        $this->assertNotContains('email_verified_at', $columns);
        $this->assertNotContains('remember_token', $columns);
    }

    // ---------- F-D-01-07 / F-D-01-08: create_v2_tables down() symmetry ----------

    public function test_create_v2_tables_down_drops_v2_payment_and_keeps_v2_settings(): void
    {
        $migration = $this->migration('2023_03_19_000000_create_v2_tables');
        $migration->up();
        $this->assertTrue(Schema::hasTable('v2_payment'));

        // v2_settings belongs to the 2023_08_14 migration.
        Schema::create('v2_settings', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('value')->nullable();
        });

        $migration->down();

        $this->assertFalse(Schema::hasTable('v2_payment'), 'down() must drop v2_payment created by up() (F-D-01-07)');
        $this->assertTrue(Schema::hasTable('v2_settings'), 'down() must not drop another migration\'s v2_settings (F-D-01-08)');
    }

    // ---------- F-D-01-13: alpn column is string ----------

    public function test_alpn_migration_creates_string_column(): void
    {
        Schema::create('v2_server_hysteria', function (Blueprint $table) {
            $table->integer('id', true);
        });
        $migration = $this->migration('2023_09_14_013244_add_column_alpn_to_server_hysteria_table');
        $migration->up();

        $type = null;
        foreach (DB::select("PRAGMA table_info('v2_server_hysteria')") as $col) {
            if ($col->name === 'alpn') {
                $type = strtolower($col->type);
            }
        }
        $this->assertNotNull($type);
        $this->assertStringContainsString('varchar', $type, 'alpn must be a string column (F-D-01-13)');
    }

    // ---------- F-D-01-19 / F-D-01-20: plan down() ----------

    private function createPostUpPlanTable(bool $withShow): void
    {
        Schema::create('v2_plan', function (Blueprint $table) use ($withShow) {
            $table->increments('id');
            $table->string('name')->nullable();
            if ($withShow) {
                $table->boolean('show')->default(false);
            }
            $table->json('prices')->nullable();
            $table->boolean('sell')->default(false);
            $table->unsignedInteger('group_id')->nullable();
            $table->unsignedBigInteger('transfer_enable')->nullable();
            $table->unsignedInteger('speed_limit')->nullable();
            $table->integer('reset_traffic_method')->nullable();
            $table->unsignedInteger('capacity_limit')->nullable()->default(0);
        });
    }

    public function test_plan_down_restores_show_from_sell(): void
    {
        $this->createPostUpPlanTable(true);
        $id = DB::table('v2_plan')->insertGetId([
            'name' => 'p', 'show' => 1, 'prices' => json_encode(['monthly' => 9.99]), 'sell' => 0,
            'group_id' => 1, 'transfer_enable' => 1024, 'speed_limit' => 0,
            'reset_traffic_method' => 0, 'capacity_limit' => 0,
        ]);

        $this->migration('2025_01_04_optimize_plan_table')->down();

        $row = DB::table('v2_plan')->where('id', $id)->first();
        $this->assertSame(999, (int) $row->month_price);
        $this->assertSame(0, (int) $row->show, 'down() must write sell back into show before dropping sell (F-D-01-19)');
        $this->assertFalse(Schema::hasColumn('v2_plan', 'sell'));
    }

    public function test_plan_down_refuses_unrestorable_widened_values(): void
    {
        $this->createPostUpPlanTable(true);
        DB::table('v2_plan')->insert([
            'name' => 'p', 'show' => 1, 'prices' => null, 'sell' => 1,
            'group_id' => 1, 'transfer_enable' => 3000000000, 'speed_limit' => 0,
            'reset_traffic_method' => 0, 'capacity_limit' => 0,
        ]);

        try {
            $this->migration('2025_01_04_optimize_plan_table')->down();
            $this->fail('down() must refuse values the original signed integer cannot hold (F-D-01-20)');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Cannot roll back plan table optimisation', $e->getMessage());
        }
    }

    public function test_plan_up_keeps_follow_system_null_default_for_reset_method(): void
    {
        // Pre-up schema (2023_03_19 shape for the touched columns).
        Schema::create('v2_plan', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('group_id');
            $table->integer('transfer_enable');
            $table->string('name');
            $table->integer('speed_limit')->nullable();
            $table->boolean('show')->default(false);
            $table->integer('month_price')->nullable();
            $table->integer('quarter_price')->nullable();
            $table->integer('half_year_price')->nullable();
            $table->integer('year_price')->nullable();
            $table->integer('two_year_price')->nullable();
            $table->integer('three_year_price')->nullable();
            $table->integer('onetime_price')->nullable();
            $table->integer('reset_price')->nullable();
            $table->integer('reset_traffic_method')->nullable();
            $table->integer('capacity_limit')->nullable();
            $table->integer('created_at')->nullable();
            $table->integer('updated_at')->nullable();
        });

        $this->migration('2025_01_04_optimize_plan_table')->up();

        $id = DB::table('v2_plan')->insertGetId(['name' => 'new', 'group_id' => 1, 'transfer_enable' => 1]);
        $row = DB::table('v2_plan')->where('id', $id)->first();
        $this->assertNull($row->reset_traffic_method, 'new rows must default to null = follow system, not 0 (F-D-01-18)');
    }

    // ---------- F-D-01-22 / 23 / 24 / 25 / 27: unified server migration ----------

    private function createLegacyServerTables(): void
    {
        Schema::create('v2_server_trojan', function (Blueprint $t) {
            $t->integer('id', true); $t->string('group_id'); $t->string('route_id')->nullable();
            $t->string('ips')->nullable(); $t->string('excludes')->nullable(); $t->integer('parent_id')->nullable();
            $t->string('tags')->nullable(); $t->string('name'); $t->string('rate', 11); $t->string('host');
            $t->string('port', 11); $t->integer('server_port'); $t->boolean('allow_insecure')->default(false);
            $t->string('server_name')->nullable(); $t->string('network')->nullable(); $t->text('networkSettings')->nullable();
            $t->boolean('show')->default(false); $t->integer('sort')->nullable(); $t->integer('created_at'); $t->integer('updated_at');
        });
        Schema::create('v2_server_vmess', function (Blueprint $t) {
            $t->integer('id', true); $t->string('group_id'); $t->string('route_id')->nullable();
            $t->string('ips')->nullable(); $t->string('excludes')->nullable(); $t->string('name');
            $t->integer('parent_id')->nullable(); $t->string('host'); $t->string('port', 11); $t->integer('server_port');
            $t->tinyInteger('tls')->default(0); $t->string('tags')->nullable(); $t->string('rate', 11); $t->string('network', 11);
            $t->text('rules')->nullable(); $t->text('networkSettings')->nullable(); $t->text('tlsSettings')->nullable();
            $t->text('ruleSettings')->nullable(); $t->text('dnsSettings')->nullable();
            $t->boolean('show')->default(false); $t->integer('sort')->nullable(); $t->integer('created_at'); $t->integer('updated_at');
        });
        Schema::create('v2_server_vless', function (Blueprint $t) {
            $t->integer('id', true); $t->text('group_id'); $t->text('route_id')->nullable();
            $t->string('ips')->nullable(); $t->string('excludes')->nullable(); $t->string('name');
            $t->integer('parent_id')->nullable(); $t->string('host'); $t->integer('port'); $t->integer('server_port');
            $t->integer('tls'); $t->text('tls_settings')->nullable(); $t->string('flow', 64)->nullable();
            $t->string('network', 11); $t->text('network_settings')->nullable(); $t->text('tags')->nullable();
            $t->string('rate', 11); $t->boolean('show')->default(false); $t->integer('sort')->nullable();
            $t->integer('created_at'); $t->integer('updated_at');
        });
        Schema::create('v2_server_shadowsocks', function (Blueprint $t) {
            $t->integer('id', true); $t->string('group_id'); $t->string('route_id')->nullable();
            $t->string('ips')->nullable(); $t->string('excludes')->nullable(); $t->integer('parent_id')->nullable();
            $t->string('tags')->nullable(); $t->string('name'); $t->string('rate', 11); $t->string('host');
            $t->string('port', 11); $t->integer('server_port'); $t->string('cipher'); $t->char('obfs', 11)->nullable();
            $t->string('obfs_settings')->nullable(); $t->tinyInteger('show')->default(0); $t->integer('sort')->nullable();
            $t->integer('created_at'); $t->integer('updated_at');
        });
        Schema::create('v2_server_hysteria', function (Blueprint $t) {
            $t->integer('id', true); $t->string('group_id'); $t->string('route_id')->nullable();
            $t->string('ips')->nullable(); $t->string('excludes')->nullable(); $t->string('name');
            $t->integer('parent_id')->nullable(); $t->string('host'); $t->string('port', 11); $t->integer('server_port');
            $t->string('tags')->nullable(); $t->string('rate', 11); $t->boolean('show')->default(false); $t->integer('sort')->nullable();
            $t->tinyInteger('version', false, true)->default(1); $t->boolean('is_obfs')->default(true);
            $t->integer('alpn')->nullable();
            $t->integer('up_mbps'); $t->integer('down_mbps'); $t->string('server_name', 64)->nullable();
            $t->boolean('insecure')->default(false); $t->integer('created_at'); $t->integer('updated_at');
        });
    }

    private function baseRow(array $extra): array
    {
        return array_merge([
            'group_id' => '[]', 'route_id' => null, 'ips' => '1.2.3.4', 'excludes' => '10.0.0.0/8',
            'name' => 'n', 'rate' => '1', 'host' => 'h.example', 'port' => '443', 'server_port' => 443,
            'tags' => null, 'show' => 0, 'sort' => null, 'created_at' => 1700000000, 'updated_at' => 1700000000,
        ], $extra);
    }

    public function test_unified_server_up_carries_lost_fields_and_clears_orphan_parent(): void
    {
        $this->createLegacyServerTables();
        DB::table('v2_server_vmess')->insert($this->baseRow([
            'id' => 5, 'parent_id' => null, 'tls' => 0, 'network' => 'tcp',
            'rules' => null, 'networkSettings' => null, 'tlsSettings' => null,
            'ruleSettings' => json_encode(['a' => 1]), 'dnsSettings' => json_encode(['servers' => ['8.8.8.8']]),
        ]));
        DB::table('v2_server_vmess')->insert($this->baseRow([
            'id' => 6, 'parent_id' => 5, 'tls' => 0, 'network' => 'tcp',
            'rules' => null, 'networkSettings' => null, 'tlsSettings' => null,
            'ruleSettings' => null, 'dnsSettings' => null,
        ]));
        DB::table('v2_server_trojan')->insert($this->baseRow([
            'id' => 7, 'parent_id' => 999, 'allow_insecure' => 0, 'server_name' => null,
            'network' => null, 'networkSettings' => null,
        ]));
        DB::table('v2_server_hysteria')->insert($this->baseRow([
            'id' => 8, 'parent_id' => null, 'version' => 2, 'is_obfs' => 0, 'alpn' => 2,
            'up_mbps' => 10, 'down_mbps' => 20, 'server_name' => null, 'insecure' => 0,
        ]));

        $migration = $this->migration('2025_01_05_131425_create_v2_server_table');
        $migration->up();

        $vmess = DB::table('v2_server')->where('type', 'vmess')->where('code', '5')->first();
        $settings = json_decode($vmess->protocol_settings, true);
        $this->assertSame(['servers' => ['8.8.8.8']], $settings['dns_settings'], 'vmess dnsSettings must be carried (F-D-01-22)');
        $this->assertSame(['a' => 1], $settings['rule_settings'], 'vmess ruleSettings must be carried (F-D-01-22)');
        $this->assertSame('10.0.0.0/8', $settings['excludes'], 'excludes must be carried (F-D-01-27)');
        $this->assertSame('1.2.3.4', $settings['ips'], 'ips must be carried (F-D-01-27)');

        $child = DB::table('v2_server')->where('type', 'vmess')->where('code', '6')->first();
        $this->assertSame((int) $vmess->id, (int) $child->parent_id, 'resolvable parent must be remapped');

        $trojan = DB::table('v2_server')->where('type', 'trojan')->where('code', '7')->first();
        $this->assertNull($trojan->parent_id, 'unresolvable parent must be cleared to null, not left as a stale legacy id (F-D-01-25)');

        $hysteria = DB::table('v2_server')->where('type', 'hysteria')->where('code', '8')->first();
        $hSettings = json_decode($hysteria->protocol_settings, true);
        $this->assertSame('h2', $hSettings['alpn'], 'legacy alpn enum 2 must be carried as h2 (F-D-01-23)');

        // down() writes everything back.
        $migration->down();
        $legacyVmess = DB::table('v2_server_vmess')->where('id', 5)->first();
        $this->assertSame(['servers' => ['8.8.8.8']], json_decode($legacyVmess->dnsSettings, true));
        $this->assertSame(['a' => 1], json_decode($legacyVmess->ruleSettings, true));
        $this->assertSame('10.0.0.0/8', $legacyVmess->excludes);
        $this->assertSame('1.2.3.4', $legacyVmess->ips);
        $legacyHysteria = DB::table('v2_server_hysteria')->where('id', 8)->first();
        $this->assertSame('h2', $legacyHysteria->alpn);
    }

    public function test_unified_server_up_tolerates_missing_legacy_tables(): void
    {
        // Fresh-install shape: no legacy tables at all (F-D-01-24).
        $migration = $this->migration('2025_01_05_131425_create_v2_server_table');
        $migration->up();
        $this->assertTrue(Schema::hasTable('v2_server'));
        $this->assertSame(0, DB::table('v2_server')->count());
    }

    // ---------- F-D-01-33: settings down() guard ----------

    public function test_settings_down_refuses_values_longer_than_255(): void
    {
        Schema::create('v2_settings', function (Blueprint $t) {
            $t->id(); $t->string('name')->unique(); $t->text('value')->nullable();
            $t->index('name', 'idx_setting_name');
        });
        DB::table('v2_settings')->insert(['name' => 'k', 'value' => str_repeat('x', 300)]);

        try {
            $this->migration('2025_06_21_000001_optimize_v2_settings_table')->down();
            $this->fail('down() must refuse to truncate values over 255 chars (F-D-01-33)');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Cannot roll back v2_settings optimisation', $e->getMessage());
        }
    }

    public function test_settings_down_succeeds_for_short_values(): void
    {
        Schema::create('v2_settings', function (Blueprint $t) {
            $t->id(); $t->string('name')->unique(); $t->text('value')->nullable();
            $t->index('name', 'idx_setting_name');
        });
        DB::table('v2_settings')->insert(['name' => 'k', 'value' => 'short']);
        $this->migration('2025_06_21_000001_optimize_v2_settings_table')->down();
        $this->assertSame('short', DB::table('v2_settings')->where('name', 'k')->value('value'));
    }

    // ---------- F-D-01-35 / 36 / 37: traffic reset fields migration ----------

    public function test_traffic_reset_migration_has_no_unbounded_memory_and_guarded_down(): void
    {
        $src = file_get_contents(database_path('migrations/2025_06_21_000003_add_traffic_reset_fields_to_users.php'));
        $this->assertStringNotContainsString("ini_set('memory_limit', '-1')", $src, 'F-D-01-35');
        $this->assertStringContainsString("Schema::hasColumn('v2_user', 'next_reset_at')", $src);

        // down() on a table where the columns pre-existed / are absent
        // must be a no-op, not a destructive drop (F-D-01-37).
        Schema::create('v2_user', function (Blueprint $t) {
            $t->integer('id', true); $t->string('email')->nullable();
        });
        $migration = $this->migration('2025_06_21_000003_add_traffic_reset_fields_to_users');
        $migration->down();
        $this->assertTrue(Schema::hasTable('v2_user'));
        $this->assertTrue(Schema::hasColumn('v2_user', 'email'));
    }

    public function test_traffic_reset_down_drops_columns_it_created(): void
    {
        Schema::create('v2_user', function (Blueprint $t) {
            $t->integer('id', true);
            $t->integer('next_reset_at')->nullable();
            $t->integer('last_reset_at')->nullable();
            $t->integer('reset_count')->default(0);
            $t->index('next_reset_at', 'idx_next_reset_at');
        });
        $migration = $this->migration('2025_06_21_000003_add_traffic_reset_fields_to_users');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('v2_user', 'next_reset_at'));
    }
}
