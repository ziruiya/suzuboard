<?php

namespace Tests\Feature\Audit;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use Tests\TestCase;

/**
 * F-P-06-01: generateCodes validates template_id with `exists`, then calls
 * GiftCardTemplate::find() outside the try block. If the template is deleted
 * between the two, find() returns null and the baseline code calls
 * $template->isAvailable() on null (an \Error the catch(\Exception) cannot
 * catch) -> unhandled 500. The alias mock reproduces that race exactly:
 * the row exists for the validator, but find() returns null.
 */
class R2P2045GenerateCodesRaceTest extends TestCase
{
    use RefreshDatabase;

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_generate_codes_with_template_deleted_mid_request_returns_404_not_error(): void
    {
        config(['cache.default' => 'array']);
        $admin = User::forceCreate([
            'email' => 'r2p2045-race@example.test', 'password' => 'fixture',
            'uuid' => 'r2p2045-race', 'token' => 'r2p2045-race', 'is_admin' => 1,
        ]);
        Sanctum::actingAs($admin);

        $templateId = (int) DB::table('v2_gift_card_template')->insertGetId([
            'name' => 'race', 'type' => 1, 'status' => 1,
            'rewards' => json_encode(['balance' => 100]),
            'admin_id' => $admin->id,
            'created_at' => time(), 'updated_at' => time(),
        ]);

        $mock = Mockery::mock('alias:App\Models\GiftCardTemplate');
        $mock->shouldReceive('find')->andReturnNull();

        $base = '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        );
        $this->postJson($base . '/gift-card/generate-codes', [
            'template_id' => $templateId, 'count' => 1,
        ])->assertNotFound()->assertJsonPath('message', '模板不存在');

        Mockery::close();
    }
}
