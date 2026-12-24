<?php

namespace Tests\Feature\Autoheal;

use App\Services\Autoheal\AutohealDb;
use App\Services\Autoheal\RuntimeIdentityCheck;
use App\Services\Autoheal\ShadowAudit;
use App\Services\Autoheal\SystemChecks;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P-09 (WS-P09EVID): connection routing + dedicated identity check.
 *
 * These tests are driver-agnostic: in the test environment the
 * dedicated identity is NOT provisioned, so the check must fail
 * closed (fail/unknown, never ok) and grant auditing must be purely
 * functional over SHOW GRANTS text.
 */
class AutohealP09IdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_dedicated_mode_requires_runtime_for_runtime_connection(): void
    {
        config([
            'autoheal.dedicated_identity_mode' => true,
            'database.connections.autoheal.username' => null,
            'database.connections.autoheal_maintenance.username' => null,
        ]);
        $this->expectException(\RuntimeException::class);
        AutohealDb::connection();
    }

    public function test_dedicated_mode_rejects_maintenance_when_both_identities_are_missing(): void
    {
        config([
            'autoheal.dedicated_identity_mode' => true,
            'database.connections.autoheal.username' => '',
            'database.connections.autoheal_maintenance.username' => '',
        ]);
        $this->expectException(\RuntimeException::class);
        AutohealDb::maintenanceConnection();
    }

    public function test_dedicated_mode_uses_runtime_when_maintenance_identity_is_missing(): void
    {
        config([
            'autoheal.dedicated_identity_mode' => true,
            'database.connections.autoheal' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'username' => 'test-runtime',
            ],
            'database.connections.autoheal_maintenance.username' => null,
        ]);
        $this->assertSame(DB::connection('autoheal'), AutohealDb::maintenanceConnection());
        $this->assertNotSame(DB::connection(), AutohealDb::maintenanceConnection());
    }

    public function test_dedicated_mode_runtime_rejects_maintenance_only_configuration(): void
    {
        config([
            'autoheal.dedicated_identity_mode' => true,
            'database.connections.autoheal.username' => null,
            'database.connections.autoheal_maintenance' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'username' => 'test-maintenance',
            ],
        ]);
        $this->assertSame(DB::connection('autoheal_maintenance'), AutohealDb::maintenanceConnection());
        $this->expectException(\RuntimeException::class);
        AutohealDb::connection();
    }

    public function test_disabled_dedicated_mode_falls_back_with_both_identities_missing(): void
    {
        config([
            'autoheal.dedicated_identity_mode' => false,
            'database.connections.autoheal.username' => null,
            'database.connections.autoheal_maintenance.username' => null,
        ]);
        $this->assertSame(DB::connection(), AutohealDb::connection());
        $this->assertSame(DB::connection(), AutohealDb::maintenanceConnection());
    }

    public function test_autoheal_connection_is_registered_and_distinct(): void
    {
        $connections = config('database.connections');
        $this->assertArrayHasKey('autoheal', $connections);
        $this->assertSame('autoheal', AutohealDb::CONNECTION);
        // F-TP-02-11: credentials must come ONLY from the AUTOHEAL_DB_*
        // env vars - no fallback expression on either side of the
        // comparison. The previous assertion compared the config value
        // against `env(...) ?: <the same config value>`, which is
        // trivially true whenever the env var is unset and could never
        // fail.
        $this->assertSame(env('AUTOHEAL_DB_USERNAME'), $connections['autoheal']['username']);
        $this->assertSame(env('AUTOHEAL_DB_PASSWORD'), $connections['autoheal']['password']);
        // Distinct from the panel identity: the panel (mysql)
        // connection resolves its credentials from DB_USERNAME /
        // DB_PASSWORD with non-empty defaults, so if the autoheal
        // identity ever fell back onto the panel credentials these
        // would become equal and fail here.
        $this->assertNotSame($connections['mysql']['username'], $connections['autoheal']['username']);
        $this->assertNotSame($connections['mysql']['password'], $connections['autoheal']['password']);
    }

    public function test_autoheal_db_routes_only_autoheal_tables(): void
    {
        $builder = AutohealDb::table('autoheal_objects');
        $this->assertSame('autoheal_objects', $builder->from);
        // The builder must be bound to the connection AutohealDb routes
        // to (dedicated when configured, documented fallback otherwise).
        $this->assertSame(
            AutohealDb::connection()->getName(),
            $builder->getConnection()->getName()
        );

        $this->expectException(\InvalidArgumentException::class);
        AutohealDb::table('v2_user');
    }

    /**
     * R-03: the maintenance connection is registered, carries ONLY the
     * AUTOHEAL_MAINT_DB_* credentials (never the panel credentials),
     * and every maintenance-routed builder/transaction is bound to
     * AutohealDb::maintenanceConnection().
     */
    public function test_maintenance_connection_is_registered_and_routed(): void
    {
        $connections = config('database.connections');
        $this->assertArrayHasKey('autoheal_maintenance', $connections);
        $this->assertSame('autoheal_maintenance', AutohealDb::MAINTENANCE_CONNECTION);
        $this->assertSame(
            env('AUTOHEAL_MAINT_DB_USERNAME') ?: null,
            $connections['autoheal_maintenance']['username']
        );
        // F-TP-02-12: the R-03 promise is that the maintenance
        // connection never carries the panel (default connection)
        // credentials. Point the default connection at panel-shaped
        // fixture credentials and require the maintenance connection
        // AS LOADED FROM CONFIG to differ on both username and
        // password. (The maintenance side is deliberately not
        // overridden here: setting it would make the comparison
        // self-fulfilling.) A config regression that aliased the
        // maintenance credentials onto the panel ones fails this.
        config([
            'database.connections.' . config('database.default') . '.username' => 'fixture-panel-user',
            'database.connections.' . config('database.default') . '.password' => 'fixture-panel-password',
        ]);
        $default = config('database.connections.' . config('database.default'));
        $maintenance = config('database.connections.autoheal_maintenance');
        $this->assertNotSame($default['username'], $maintenance['username'] ?? null);
        $this->assertNotSame($default['password'], $maintenance['password'] ?? null);

        $builder = AutohealDb::maintenanceTable('autoheal_observations');
        $this->assertSame('autoheal_observations', $builder->from);
        $this->assertSame(
            AutohealDb::maintenanceConnection()->getName(),
            $builder->getConnection()->getName()
        );

        $this->expectException(\InvalidArgumentException::class);
        AutohealDb::maintenanceTable('v2_user');
    }

    /**
     * R-03: ShadowAudit::deleteWhere (the single DELETE path used by
     * retention and registry edge reconciliation) actually deletes on
     * the maintenance route and writes its delete_bulk audit row.
     */
    public function test_delete_where_deletes_and_audits_via_maintenance_route(): void
    {
        // F-TP-02-14: give the maintenance connection its own physical
        // sqlite database so the route is distinguishable from the
        // default connection (previously both pointed at the same
        // test database and the result could not prove the route).
        // The same object_id row exists on BOTH databases; only the
        // maintenance copy may be deleted, and the audit row must land
        // on the maintenance database.
        // DatabaseIsolation only permits panel_test_*.sqlite files
        // directly inside the system temp dir.
        $path = sys_get_temp_dir() . '/panel_test_maint_' . uniqid() . '.sqlite';
        touch($path);
        config(['database.connections.autoheal_maintenance' => [
            'driver' => 'sqlite', 'database' => $path, 'prefix' => '',
            'username' => 'fixture-maintenance-user', 'password' => 'fixture-maintenance-password',
        ]]);
        DB::purge('autoheal_maintenance');
        $maint = DB::connection('autoheal_maintenance');
        $maint->getSchemaBuilder()->create('autoheal_observations', function ($table) {
            $table->increments('id');
            $table->unsignedBigInteger('object_id');
            $table->string('source')->nullable();
            $table->string('signal')->nullable();
            $table->text('value')->nullable();
            $table->dateTime('observed_at')->nullable();
            $table->dateTime('received_at')->nullable();
            $table->dateTime('evidence_expires_at')->nullable();
        });
        $maint->getSchemaBuilder()->create('autoheal_shadow_audit', function ($table) {
            $table->increments('id');
            $table->string('table_name');
            $table->unsignedBigInteger('row_id')->nullable();
            $table->string('action');
            $table->string('actor')->nullable();
            $table->dateTime('created_at')->nullable();
        });
        try {
            $row = [
                'object_id' => 1, 'source' => 'agent', 'signal' => 'agent.instance',
                'value' => '{}', 'observed_at' => '2026-01-01 00:00:00',
                'received_at' => '2026-01-01 00:00:00', 'evidence_expires_at' => '2026-01-01 01:00:00',
            ];
            DB::table('autoheal_observations')->insert($row);
            $maint->table('autoheal_observations')->insert($row);

            $deleted = ShadowAudit::deleteWhere('autoheal_observations', fn ($q) => $q->where('object_id', 1), 'test');

            $this->assertSame(1, $deleted);
            $this->assertSame(0, $maint->table('autoheal_observations')->count());
            $this->assertSame(1, DB::table('autoheal_observations')->count(),
                'the default-connection copy must survive a maintenance-routed delete');
            $this->assertSame(1, $maint->table('autoheal_shadow_audit')
                ->where('table_name', 'autoheal_observations')
                ->where('action', 'delete_bulk')->where('actor', 'test')->count());
            $this->assertSame(0, DB::table('autoheal_shadow_audit')->count(),
                'the audit row must be written on the maintenance route, not the default connection');
        } finally {
            DB::purge('autoheal_maintenance');
            @unlink($path);
        }
    }

    /**
     * R-04: runP09 must never report the old over-claiming status word
     * 'least_privilege_verified'. Without a dedicated identity in the
     * test environment it reports dedicated_identity_not_in_effect and
     * the recorded system_checks row is 'failed' (the verified branch
     * maps to 'dedicated_connection_verified' + 'warning' - see
     * SystemChecks::runP09()).
     */
    public function test_run_p09_never_reports_least_privilege_verified(): void
    {
        $out = (new SystemChecks())->runP09(CarbonImmutable::parse('2026-12-06T12:00:00Z'));
        $this->assertNotSame('least_privilege_verified', $out['runtime_identity']);
        $this->assertSame('dedicated_identity_not_in_effect', $out['runtime_identity']);
        $row = DB::table('autoheal_system_checks')->where('check_name', 'p09_runtime_identity')->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertSame('failed', $row->status);
        $detail = json_decode($row->detail, true);
        $this->assertSame('dedicated_identity_not_in_effect', $detail['identity_status']);
    }

    public function test_identity_check_never_ok_without_dedicated_identity(): void
    {
        $result = (new RuntimeIdentityCheck())->verify();
        $this->assertNotSame(RuntimeIdentityCheck::STATUS_OK, $result['status']);
        $this->assertContains($result['status'], [
            RuntimeIdentityCheck::STATUS_FAIL,
            RuntimeIdentityCheck::STATUS_UNKNOWN,
        ]);
    }

    public function test_grant_violations_accept_frozen_matrix_shape(): void
    {
        // F-TP-02-13: synthetic fixture identities only - no
        // production database name, account name or host address.
        $grants = [
            'GRANT USAGE ON *.* TO \'fixture_runtime\'@\'192.0.2.10\'',
            'GRANT SELECT, INSERT, UPDATE ON `fixturedb`.`autoheal_objects` TO \'fixture_runtime\'@\'192.0.2.10\'',
            'GRANT SELECT, INSERT ON `fixturedb`.`autoheal_shadow_audit` TO \'fixture_runtime\'@\'192.0.2.10\'',
            'GRANT SELECT (id, banned, expired_at) ON `fixturedb`.`v2_user` TO \'fixture_runtime\'@\'192.0.2.10\'',
        ];
        $this->assertSame([], RuntimeIdentityCheck::grantViolations($grants));
    }

    public function test_grant_violations_reject_write_outside_autoheal_when_grantee_name_contains_autoheal(): void
    {
        // F-P-16-12: the grantee username itself contains 'autoheal_';
        // a whole-line substring check would mistake the TO clause for
        // an autoheal_* table target and pass these out-of-scope writes.
        $grants = [
            'GRANT USAGE ON *.* TO \'autoheal_runtime\'@\'172.18.0.1\'',
            'GRANT INSERT, UPDATE ON `panel`.`v2_order` TO \'autoheal_runtime\'@\'172.18.0.1\'',
            'GRANT SELECT, INSERT ON `panel`.`autoheal_observations` TO \'autoheal_runtime\'@\'172.18.0.1\'',
        ];
        $violations = RuntimeIdentityCheck::grantViolations($grants);
        $this->assertTrue(collect($violations)->contains(fn ($v) => str_contains($v, 'outside autoheal_')));
    }

    public function test_grant_violations_reject_db_wide_write_when_grantee_name_contains_autoheal(): void
    {
        $grants = [
            'GRANT UPDATE ON `panel`.* TO \'autoheal_runtime\'@\'172.18.0.1\'',
        ];
        $violations = RuntimeIdentityCheck::grantViolations($grants);
        $this->assertTrue(collect($violations)->contains(fn ($v) => str_contains($v, 'outside autoheal_')));
    }

    public function test_grant_violations_accept_autoheal_table_write_for_autoheal_named_grantee(): void
    {
        $grants = [
            'GRANT SELECT, INSERT, UPDATE ON `panel`.`autoheal_health_states` TO \'autoheal_runtime\'@\'172.18.0.1\'',
        ];
        $this->assertSame([], RuntimeIdentityCheck::grantViolations($grants));
    }

    public function test_grant_violations_reject_panel_identity_shape(): void
    {
        $grants = [
            'GRANT ALL PRIVILEGES ON *.* TO \'fixture_panel\'@\'%\' WITH GRANT OPTION',
            'GRANT SELECT, INSERT, UPDATE, DELETE ON `fixturedb`.`autoheal_observations` TO \'fixture_panel\'@\'%\'',
            'GRANT UPDATE ON `fixturedb`.`v2_order` TO \'fixture_panel\'@\'%\'',
        ];
        $violations = RuntimeIdentityCheck::grantViolations($grants);
        $this->assertNotEmpty($violations);
        $this->assertTrue(collect($violations)->contains(fn ($v) => str_contains($v, 'DELETE')));
        $this->assertTrue(collect($violations)->contains(fn ($v) => str_contains($v, 'ALL PRIVILEGES')));
        $this->assertTrue(collect($violations)->contains(fn ($v) => str_contains($v, 'outside autoheal_')));
    }
}
