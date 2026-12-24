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
        $sensitive = $registry->sensitive();
        $this->assertArrayHasKey('relay.config', $sensitive);
        // Completeness (F-TP-17-15): sensitive() must be exactly the
        // shipped contracts whose field_policy is 'full' — a contract
        // silently dropped from (or added to) the set fails here.
        $expectedSensitive = array_keys(array_filter(
            $registry->all(),
            fn ($entry) => ($entry['field_policy'] ?? null) === 'full'
        ));
        sort($expectedSensitive);
        $actualSensitive = array_keys($sensitive);
        sort($actualSensitive);
        $this->assertSame($expectedSensitive, $actualSensitive);
        $this->assertArrayNotHasKey('auth.login', $sensitive);
        foreach (array_keys($registry->find('relay.config')) as $key) {
            $copy = $registry->all();
            unset($copy['relay.config'][$key]);
            $problems = $registry->validate($copy);
            $this->assertNotEmpty($problems, $key);
            // The report must name the removed key itself (F-TP-17-14):
            // an unrelated validation failure must not make this pass.
            $this->assertNotEmpty(
                array_filter($problems, fn ($problem) => str_contains($problem, $key)),
                "removing {$key} must be reported against that key"
            );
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
