<?php

namespace Tests\Feature\Audit;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * R2-P2-048 / F-P-09-16: UserController::ban must never include
 * administrators or the acting admin in the affected set, for any scope.
 */
class R2P2048P09BanProtectionTest extends TestCase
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
        $this->admin = $this->createUser('operator', ['is_admin' => true]);
        Sanctum::actingAs($this->admin);
    }

    private function createUser(string $name, array $attributes = []): User
    {
        return User::forceCreate($attributes + [
            'email' => $name . '@example.test', 'password' => 'fixture',
            'uuid' => $name, 'token' => $name,
        ]);
    }

    public function test_ban_all_never_bans_admins_or_actor_but_still_bans_regular_users(): void
    {
        $otherAdmin = $this->createUser('other-admin', ['is_admin' => true]);
        $regular = $this->createUser('regular');
        $adminTokenCount = \Laravel\Sanctum\PersonalAccessToken::where('tokenable_id', $otherAdmin->id)->count();

        $this->postJson($this->adminPath . '/user/ban', ['scope' => 'all'])
            ->assertOk()->assertJsonPath('data', true);

        $this->assertTrue((bool) $regular->refresh()->banned);
        $this->assertFalse((bool) $otherAdmin->refresh()->banned);
        $this->assertFalse((bool) $this->admin->refresh()->banned);
        $this->assertSame($adminTokenCount, \Laravel\Sanctum\PersonalAccessToken::where('tokenable_id', $otherAdmin->id)->count());
    }

    public function test_ban_filtered_matching_admin_email_does_not_ban_that_admin(): void
    {
        $otherAdmin = $this->createUser('filtered-admin', ['is_admin' => true]);

        $this->postJson($this->adminPath . '/user/ban', [
            'scope' => 'filtered',
            'filter' => [['id' => 'email', 'value' => 'eq:' . $otherAdmin->email]],
        ])->assertOk()->assertJsonPath('data', true);

        $this->assertFalse((bool) $otherAdmin->refresh()->banned);
    }

    public function test_ban_selected_explicitly_listing_an_admin_does_not_ban_them(): void
    {
        $otherAdmin = $this->createUser('selected-admin', ['is_admin' => true]);
        $regular = $this->createUser('selected-regular');

        $this->postJson($this->adminPath . '/user/ban', [
            'scope' => 'selected',
            'user_ids' => [$otherAdmin->id, $regular->id, $this->admin->id],
        ])->assertOk()->assertJsonPath('data', true);

        $this->assertTrue((bool) $regular->refresh()->banned);
        $this->assertFalse((bool) $otherAdmin->refresh()->banned);
        $this->assertFalse((bool) $this->admin->refresh()->banned);
    }
}
