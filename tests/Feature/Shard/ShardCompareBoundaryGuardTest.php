<?php

namespace Tests\Feature\Shard;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShardCompareBoundaryGuardTest extends TestCase
{
    use RefreshDatabase;

    private function boundaryValue(): ?string
    {
        $value = Setting::query()->where('name', 'shard_boundary_enabled')->value('value');

        return $value === null ? null : (string) $value;
    }

    public function test_verify_boundary_write_is_refused_outside_a_replica(): void
    {
        $baseline = tempnam(sys_get_temp_dir(), 'shard-baseline-') . '.json';

        $this->artisan('shard:compare', ['action' => 'capture', '--baseline' => $baseline])
            ->assertExitCode(0);
        $this->assertFileExists($baseline);

        // The setting row is seeded by migrations with value '0'.
        $this->assertSame('0', $this->boundaryValue());

        // SHARD_COMPARE_REPLICA is not set in the test environment, so the
        // boundary write must be refused and the setting left untouched.
        $this->artisan('shard:compare', [
            'action' => 'verify', '--baseline' => $baseline, '--boundary' => 'on',
        ])->assertExitCode(1);

        $this->assertSame('0', $this->boundaryValue());

        @unlink($baseline);
    }

    public function test_verify_boundary_is_restored_after_a_replica_run(): void
    {
        $_SERVER['SHARD_COMPARE_REPLICA'] = '1';
        $_ENV['SHARD_COMPARE_REPLICA'] = '1';
        try {
            $baseline = tempnam(sys_get_temp_dir(), 'shard-baseline-') . '.json';
            $this->artisan('shard:compare', ['action' => 'capture', '--baseline' => $baseline])
                ->assertExitCode(0);
            $this->assertSame('0', $this->boundaryValue());

            $this->artisan('shard:compare', [
                'action' => 'verify', '--baseline' => $baseline, '--boundary' => 'on',
            ])->assertExitCode(0);

            // The temporary boundary value must not persist after the run:
            // the original value '0' must have been restored.
            $this->assertSame('0', $this->boundaryValue());
            @unlink($baseline);
        } finally {
            unset($_SERVER['SHARD_COMPARE_REPLICA'], $_ENV['SHARD_COMPARE_REPLICA']);
        }
    }
}
