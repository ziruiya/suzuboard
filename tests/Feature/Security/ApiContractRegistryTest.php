<?php

namespace Tests\Feature\Security;

use App\Services\ApiContractRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiContractRegistryTest extends TestCase
{
    use RefreshDatabase;

    public function test_shipped_contracts_and_required_dimensions(): void
    {
        $registry = app(ApiContractRegistry::class);
        $this->assertSame([], $registry->validate());
        $this->assertSame('registered-only', $registry->find('auth.login')['field_policy']);
        $this->assertNull($registry->find('unknown'));
        $this->assertArrayHasKey('relay.config', $registry->sensitive());
        foreach (array_keys($registry->find('relay.config')) as $key) {
            $copy = $registry->all();
            unset($copy['relay.config'][$key]);
            $this->assertNotEmpty($registry->validate($copy), $key);
        }
        $copy = $registry->all();
        $copy['relay.config']['response_fields'] = [];
        $this->assertNotEmpty($registry->validate($copy));
    }

    public function test_removal_requires_a_matching_deprecation_even_for_registered_only(): void
    {
        $registry = app(ApiContractRegistry::class);
        $copy = $registry->all();
        $copy['auth.login']['removed_fields'] = ['legacy'];
        $this->assertNotEmpty($registry->validate($copy));
        $copy['auth.login']['deprecated_fields'][] = ['field' => 'legacy', 'since' => 'v1', 'removal_version' => 'v2'];
        $this->assertSame([], $registry->validate($copy));
        $copy['relay.ack']['response_fields'][] = ['field' => 'legacy', 'status' => 'removed'];
        $this->assertNotEmpty($registry->validate($copy));
    }
}
