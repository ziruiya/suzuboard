<?php

namespace Tests\Unit;

use App\Http\Requests\Admin\ServerSave;
use Tests\TestCase;

/**
 * F-P-11-10 (wave7 T2B): the suzu_profile contract moved to
 * config/suzu_profile.php; the shipped values must stay byte-identical
 * to the previous in-code contract in ServerSave.
 */
class SuzuProfileConfigTest extends TestCase
{
    public function test_config_matches_the_legacy_contract(): void
    {
        $this->assertSame(['sw1', 'ss1'], config('suzu_profile.codes'));
        $this->assertSame(['required', 'optional', 'direct'], config('suzu_profile.relay_policies'));
        $this->assertSame(['draft', 'staging', 'canary', 'production', 'disabled'], config('suzu_profile.rollout_stages'));
        $this->assertSame(['vless', 'ws'], config('suzu_profile.profiles.sw1'));
        $this->assertSame(['trojan', 'grpc'], config('suzu_profile.profiles.ss1'));
        $this->assertSame('Suzu profile requires its matching wire protocol and transport.', config('suzu_profile.messages.protocol_mismatch'));
    }

    public function test_server_save_rules_are_built_from_config_with_identical_strings(): void
    {
        $request = ServerSave::create('/', 'POST', ['type' => 'vless']);
        $rules = $request->rules();
        $this->assertSame('required_with:suzu_profile|in:sw1,ss1', $rules['suzu_profile.code']);
        $this->assertSame('sometimes|in:required,optional,direct', $rules['suzu_profile.relay_policy']);
        $this->assertSame('sometimes|in:draft,staging,canary,production,disabled', $rules['suzu_profile.rollout_stage']);
    }
}
