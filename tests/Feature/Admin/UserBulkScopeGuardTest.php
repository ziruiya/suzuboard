<?php

namespace Tests\Feature\Admin;

use App\Jobs\SendEmailJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * FIX-P3 (F-P-09-5 / F-P-09-69): Admin\UserController::resolveScope must be
 * fail-closed. A missing or malformed `scope` on the bulk endpoints
 * (ban / sendMail / dumpCSV) must be rejected with zero effect on any
 * user — it must never fall back to 'all' or be inferred from
 * user_ids/filter. Only an explicit legal scope may execute, with the
 * previous behaviour preserved.
 */
class UserBulkScopeGuardTest extends TestCase
{
    use RefreshDatabase;

    private string $adminPath;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminPath = '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        );
        $this->admin = $this->createUser('admin', ['is_admin' => true]);
        Sanctum::actingAs($this->admin);
    }

    public function test_ban_without_scope_is_rejected_and_bans_nobody(): void
    {
        $victim = $this->createUser('victim');
        $adminAuthVersion = $this->admin->auth_version;
        $victimAuthVersion = $victim->auth_version;

        // Completely empty request.
        $this->postJson($this->adminPath . '/user/ban', [])
            ->assertStatus(422);

        // user_ids present but no explicit scope: must not be inferred.
        $this->postJson($this->adminPath . '/user/ban', ['user_ids' => [$victim->id]])
            ->assertStatus(422);

        // filter present but no explicit scope: must not be inferred.
        $this->postJson($this->adminPath . '/user/ban', [
            'filter' => [['id' => 'email', 'value' => 'eq:' . $victim->email]],
        ])->assertStatus(422);

        $this->assertFalse((bool) $victim->refresh()->banned);
        $this->assertFalse((bool) $this->admin->refresh()->banned);
        $this->assertSame($victimAuthVersion, $victim->auth_version);
        $this->assertSame($adminAuthVersion, $this->admin->auth_version);
    }

    public function test_ban_with_malformed_scope_is_rejected_and_bans_nobody(): void
    {
        $victim = $this->createUser('victim');

        foreach (['ALL', 'All', 'foo', '', ' selected', 'selected ', 0, 123, true, ['all']] as $badScope) {
            $this->postJson($this->adminPath . '/user/ban', ['scope' => $badScope])
                ->assertStatus(422);
        }

        $this->assertFalse((bool) $victim->refresh()->banned);
        $this->assertFalse((bool) $this->admin->refresh()->banned);
    }

    public function test_send_mail_without_or_with_malformed_scope_sends_nothing(): void
    {
        Bus::fake();
        $this->createUser('victim');
        $payload = ['subject' => 'Fixture', 'content' => 'Fixture'];

        $this->postJson($this->adminPath . '/user/sendMail', $payload)
            ->assertStatus(422);
        $this->postJson($this->adminPath . '/user/sendMail', $payload + ['scope' => 'bogus'])
            ->assertStatus(422);
        $this->postJson($this->adminPath . '/user/sendMail', $payload + ['scope' => ['all']])
            ->assertStatus(422);

        Bus::assertNotDispatched(SendEmailJob::class);
    }

    public function test_dump_csv_without_or_with_malformed_scope_exports_nothing(): void
    {
        $this->createUser('victim');

        $this->postJson($this->adminPath . '/user/dumpCSV', [])
            ->assertStatus(422);
        $this->postJson($this->adminPath . '/user/dumpCSV', ['scope' => 'bogus'])
            ->assertStatus(422);
        $this->postJson($this->adminPath . '/user/dumpCSV', ['scope' => 'ALL'])
            ->assertStatus(422);
    }

    public function test_selected_scope_without_valid_user_ids_is_rejected(): void
    {
        Bus::fake();
        $victim = $this->createUser('victim');
        $payload = ['subject' => 'Fixture', 'content' => 'Fixture'];

        $this->postJson($this->adminPath . '/user/ban', ['scope' => 'selected'])
            ->assertStatus(422);
        $this->postJson($this->adminPath . '/user/ban', ['scope' => 'selected', 'user_ids' => ['not-a-number']])
            ->assertStatus(422);
        $this->postJson($this->adminPath . '/user/sendMail', $payload + ['scope' => 'selected'])
            ->assertStatus(422);
        $this->postJson($this->adminPath . '/user/dumpCSV', ['scope' => 'selected', 'user_ids' => []])
            ->assertStatus(422);

        $this->assertFalse((bool) $victim->refresh()->banned);
        Bus::assertNotDispatched(SendEmailJob::class);
    }

    public function test_explicit_selected_scope_ban_only_affects_selected_users(): void
    {
        $victim = $this->createUser('victim');
        $bystander = $this->createUser('bystander');

        $this->postJson($this->adminPath . '/user/ban', [
            'scope' => 'selected',
            'user_ids' => [$victim->id],
        ])->assertOk()->assertJsonPath('data', true);

        $this->assertTrue((bool) $victim->refresh()->banned);
        $this->assertFalse((bool) $bystander->refresh()->banned);
        // The acting admin is never swept up by a bulk ban that did not
        // explicitly select them.
        $this->assertFalse((bool) $this->admin->refresh()->banned);
    }

    public function test_explicit_selected_scope_send_mail_and_dump_csv_work(): void
    {
        Bus::fake();
        $victim = $this->createUser('victim');
        $bystander = $this->createUser('bystander');

        $this->postJson($this->adminPath . '/user/sendMail', [
            'scope' => 'selected',
            'user_ids' => [$victim->id],
            'subject' => 'Fixture',
            'content' => 'Fixture',
        ])->assertOk()->assertJsonPath('data', true);
        Bus::assertDispatchedTimes(SendEmailJob::class, 1);

        $response = $this->postJson($this->adminPath . '/user/dumpCSV', [
            'scope' => 'selected',
            'user_ids' => [$victim->id],
        ]);
        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString($victim->email, $csv);
        $this->assertStringNotContainsString($bystander->email, $csv);
    }

    public function test_explicit_filtered_and_all_scopes_still_work(): void
    {
        Bus::fake();
        $first = $this->createUser('first');
        $second = $this->createUser('second');

        $this->postJson($this->adminPath . '/user/sendMail', [
            'scope' => 'filtered',
            'filter' => [['id' => 'email', 'value' => 'eq:' . $first->email]],
            'subject' => 'Fixture',
            'content' => 'Fixture',
        ])->assertOk()->assertJsonPath('data', true);
        Bus::assertDispatchedTimes(SendEmailJob::class, 1);

        // An explicit 'all' remains a legal, deliberate choice.
        $this->postJson($this->adminPath . '/user/ban', ['scope' => 'all'])
            ->assertOk()->assertJsonPath('data', true);
        $this->assertTrue((bool) $first->refresh()->banned);
        $this->assertTrue((bool) $second->refresh()->banned);
        // F-TP-01-09 re-pinned per rereview verdict B (R2-P2-048,
        // F-P-09-16): the bulk-ban builder always excludes admins and
        // the operator, so scope 'all' bans every ordinary user but
        // can never lock the acting admin (or any admin) out. The
        // operator-state assertion F-TP-01-09 asked for is exactly
        // this assertFalse on the acting admin.
        $this->assertFalse((bool) $this->admin->refresh()->banned);
    }

    public function test_bulk_endpoints_reject_non_admin_and_guest_callers(): void
    {
        // F-TP-01-08: this file only ever calls the bulk endpoints as an
        // admin. Non-admin and unauthenticated callers must be refused by
        // all three endpoints with zero effect.
        Bus::fake();
        $victim = $this->createUser('victim');
        $mail = ['subject' => 'Fixture', 'content' => 'Fixture'];

        Sanctum::actingAs($this->createUser('regular'));
        $this->postJson($this->adminPath . '/user/ban', ['scope' => 'all'])->assertForbidden();
        $this->postJson($this->adminPath . '/user/sendMail', $mail + ['scope' => 'all'])->assertForbidden();
        $this->postJson($this->adminPath . '/user/dumpCSV', ['scope' => 'all'])->assertForbidden();

        // Guests are refused with 403 by the admin middleware (measured),
        // not 401.
        $this->app['auth']->forgetGuards();
        $this->postJson($this->adminPath . '/user/ban', ['scope' => 'all'])->assertForbidden();
        $this->postJson($this->adminPath . '/user/sendMail', $mail + ['scope' => 'all'])->assertForbidden();
        $this->postJson($this->adminPath . '/user/dumpCSV', ['scope' => 'all'])->assertForbidden();

        $this->assertFalse((bool) $victim->refresh()->banned);
        Bus::assertNotDispatched(SendEmailJob::class);
    }

    private function createUser(string $name, array $attributes = []): User
    {
        return User::forceCreate($attributes + [
            'email' => $name . '@example.test', 'password' => 'fixture',
            'uuid' => $name, 'token' => $name,
        ]);
    }
}
