<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminTotpCredential;
use App\Models\User;
use App\Services\Auth\TotpService;
use Laravel\Sanctum\Sanctum;
use Tests\TotpTestCase;

class TotpManagementTest extends TotpTestCase
{
    private function start(User $user): string
    {
        Sanctum::actingAs($user);
        return dirname(route('totp.setup', [], false));
    }

    private function authenticator(string $secret): string
    {
        $bits = '';
        foreach (str_split($secret) as $letter) {
            $bits .= str_pad(decbin(strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $letter)), 5, '0', STR_PAD_LEFT);
        }
        $key = pack('C*', ...array_map('bindec', str_split($bits, 8)));
        $digest = hash_hmac('sha1', pack('N2', 0, intdiv(now()->timestamp, 30)), $key, true);
        $value = unpack('N', substr($digest, ord($digest[19]) & 15, 4))[1] & 0x7fffffff;
        return sprintf('%06d', $value % 1000000);
    }

    public function test_setup_enable_rotate_disable_and_audit(): void
    {
        $user = $this->makeUser(['is_admin' => 1]); // F-TP-25-20: explicit admin opt-in
        $base = $this->start($user);
        $setup = $this->postJson("$base/setup")->assertOk()->json('data');
        $secret = $setup['secret'];
        $this->assertStringContainsString('secret=' . $secret, $setup['otpauth_url']);
        $this->assertStringNotContainsString($secret, AdminTotpCredential::first()->secret_encrypted);
        $this->getJson("$base/status")->assertJsonPath('data.enabled', false);
        $code = $this->authenticator($secret);
        $codes = $this->postJson("$base/enable", compact('code'))->assertOk()
            ->assertJsonCount(10, 'data.recovery_codes')->assertDontSee($secret)->json('data.recovery_codes');
        $this->postJson("$base/setup")->assertStatus(409)->assertDontSee($secret);
        $this->getJson("$base/status")->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.recovery_codes_remaining', 10)->assertJsonMissingPath('data.secret')
            ->assertJsonMissingPath('data.recovery_codes')->assertDontSee($secret);
        $fresh = $this->postJson("$base/recovery/regenerate", ['password' => 'password123', 'code' => $codes[0]])
            ->assertOk()->assertJsonCount(10, 'data.recovery_codes')->json('data.recovery_codes');
        $this->postJson("$base/disable", ['password' => 'password123', 'code' => $codes[1]])->assertStatus(400);
        $this->postJson("$base/disable", ['password' => 'wrong', 'code' => $fresh[0]])->assertStatus(400);
        $this->postJson("$base/disable", ['password' => 'password123', 'code' => $fresh[0]])->assertOk();
        $this->getJson("$base/status")->assertJsonPath('data.enabled', false)->assertJsonPath('data.recovery_codes_remaining', 0);
        $this->postJson('/api/v1/passport/auth/login', ['email' => $user->email, 'password' => 'password123'])
            ->assertOk()->assertJsonStructure(['data' => ['auth_data']]);
        foreach (['setup', 'enable', 'recovery_regenerate', 'disable'] as $event) {
            $this->assertDatabaseHas('v2_admin_audit_log', ['action' => "totp.$event", 'response_status' => 200]);
        }
        foreach (AdminAuditLog::all() as $row) {
            $this->assertSame(['actor_id' => $user->id, 'target_id' => $user->id], json_decode($row->request_data, true));
        }
    }

    public function test_reset_requires_another_admin_and_actor_password(): void
    {
        $actor = $this->makeUser(['is_admin' => 1]); // F-TP-25-20
        $target = $this->makeUser(['password' => bcrypt('other-password'), 'is_admin' => 1]); // F-TP-25-20
        $regular = $this->makeUser(['is_admin' => 0]);
        // F-P-09-04 (R2-P2-048): reset now also requires the actor's own
        // second factor; the actor must be enrolled for a reset to pass.
        $this->enroll($actor);
        $this->enroll($target);
        (new TotpService())->generateSet($target);
        $base = $this->start($actor);
        $password = ['password' => 'password123', 'code' => 'invalid-code'];
        $this->postJson("$base/reset/$actor->id", $password)->assertForbidden();
        $this->postJson("$base/reset/$regular->id", $password)->assertNotFound();
        $this->postJson("$base/reset/$target->id", ['password' => 'other-password', 'code' => 'invalid-code'])->assertForbidden();
        $this->postJson("$base/reset/$target->id", ['password' => 'password123', 'code' => $this->authenticator('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ')])->assertOk();
        $this->assertDatabaseMissing('admin_totp_credentials', ['user_id' => $target->id]);
        $this->assertDatabaseMissing('admin_totp_recovery_codes', ['user_id' => $target->id]);
        $row = AdminAuditLog::whereAction('totp.reset_by_admin')->whereResponseStatus(200)->firstOrFail();
        $this->assertEquals($actor->id, $row->admin_id);
        $this->assertSame(['actor_id' => $actor->id, 'target_id' => $target->id], json_decode($row->request_data, true));
    }

    public function test_non_admin_and_guest_callers_are_rejected_from_management_endpoints(): void
    {
        // F-TP-01-06: the non-admin in the reset test above is only ever a
        // reset *target*. Here non-admin and unauthenticated callers try to
        // drive setup / disable / reset themselves and must be refused.
        $admin = $this->makeUser();
        $base = dirname(route('totp.setup', [], false));

        // Guest: no login state at all. The admin middleware refuses
        // unauthenticated callers with 403 (measured), not 401.
        $this->postJson("$base/setup")->assertForbidden();
        $this->postJson("$base/disable", ['password' => 'password123', 'code' => '000000'])->assertForbidden();
        $this->postJson("$base/reset/$admin->id", ['password' => 'password123'])->assertForbidden();

        // Non-admin caller: authenticated, but not an administrator.
        $regular = $this->makeUser(['is_admin' => 0]);
        Sanctum::actingAs($regular);
        $this->postJson("$base/setup")->assertForbidden();
        $this->postJson("$base/disable", ['password' => 'password123', 'code' => '000000'])->assertForbidden();
        $this->postJson("$base/reset/$admin->id", ['password' => 'password123'])->assertForbidden();

        $this->assertDatabaseMissing('admin_totp_credentials', ['user_id' => $regular->id]);
        $this->assertDatabaseHas('v2_user', ['id' => $admin->id]);
    }
}
