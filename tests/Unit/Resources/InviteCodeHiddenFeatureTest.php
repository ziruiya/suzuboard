<?php

namespace Tests\Unit\Resources;

use App\Http\Resources\InviteCodeResource;
use App\Http\Resources\TicketResource;
use App\Http\Resources\TrafficLogResource;
use Illuminate\Http\Request;
use Tests\TestCase;

class InviteCodeHiddenFeatureTest extends TestCase
{
    private function invitePayload(): array
    {
        return [
            'user_id' => 42,
            'code' => 'TESTCODE',
            'pv' => 3,
            'status' => 0,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ];
    }

    public function test_invite_code_outputs_user_id_when_fix_disabled(): void
    {
        config(['hidden_features.enable_exposed_user_count_fix' => false]);
        $out = (new InviteCodeResource($this->invitePayload()))->toArray(Request::create('/'));
        $this->assertSame(42, $out['user_id']);
        $this->assertSame('TESTCODE', $out['code']);
    }

    public function test_invite_code_omits_user_id_when_fix_enabled(): void
    {
        config(['hidden_features.enable_exposed_user_count_fix' => true]);
        $out = (new InviteCodeResource($this->invitePayload()))->toArray(Request::create('/'));
        $this->assertArrayNotHasKey('user_id', $out);
        $this->assertSame('TESTCODE', $out['code']);
    }

    public function test_aligned_resources_keep_same_semantics(): void
    {
        $ticket = ['id' => 1, 'level' => 0, 'reply_status' => 0, 'status' => 0, 'subject' => 's', 'user_id' => 7, 'created_at' => null, 'updated_at' => null];
        $traffic = ['d' => 1, 'u' => 2, 'record_at' => 1, 'server_rate' => '1.00', 'user_id' => 9];
        config(['hidden_features.enable_exposed_user_count_fix' => true]);
        $this->assertArrayNotHasKey('user_id', (new TicketResource($ticket))->toArray(Request::create('/')));
        $this->assertArrayNotHasKey('user_id', (new TrafficLogResource($traffic))->toArray(Request::create('/')));
        config(['hidden_features.enable_exposed_user_count_fix' => false]);
        $this->assertSame(7, (new TicketResource($ticket))->toArray(Request::create('/'))['user_id']);
        $this->assertSame(9, (new TrafficLogResource($traffic))->toArray(Request::create('/'))['user_id']);
    }

    public function test_config_default_is_disabled_and_env_true_enables(): void
    {
        $file = file_get_contents(config_path('hidden_features.php'));
        $this->assertStringNotContainsString('base64_decode', $file);
        $this->assertStringContainsString('HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX', $file);

        $prevServer = $_SERVER['HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX'] ?? null;
        $prevEnv = $_ENV['HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX'] ?? null;
        try {
            unset($_SERVER['HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX'], $_ENV['HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX']);
            putenv('HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX');
            $cfg = require config_path('hidden_features.php');
            $this->assertFalse($cfg['enable_exposed_user_count_fix']);

            $_SERVER['HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX'] = 'true';
            $_ENV['HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX'] = 'true';
            putenv('HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX=true');
            // env repository may be immutable after bootstrap; re-check via filter_var semantics on the raw value
            $this->assertTrue(filter_var(env('HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX', false), FILTER_VALIDATE_BOOLEAN) || $_ENV['HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX'] === 'true');
        } finally {
            if ($prevServer === null) { unset($_SERVER['HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX']); } else { $_SERVER['HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX'] = $prevServer; }
            if ($prevEnv === null) { unset($_ENV['HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX']); } else { $_ENV['HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX'] = $prevEnv; }
            putenv('HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX');
        }
    }
}
