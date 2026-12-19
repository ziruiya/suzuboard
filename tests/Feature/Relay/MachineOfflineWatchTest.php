<?php

namespace Tests\Feature\Relay;

use App\Models\RelayAuditLog;
use App\Models\RelayRevocation;
use Illuminate\Support\Facades\Log;

class MachineOfflineWatchTest extends RelayTestCase
{
    public function test_fresh_then_stale_heartbeat_and_hourly_throttle(): void
    {
        $machine = $this->enableRelay($this->makeMachine('watched'));
        $machine->forceFill(['last_seen_at' => now()->timestamp])->save();
        Log::spy();
        $alerts = RelayAuditLog::where('action', 'machine.offline_alert');
        $this->artisan('relay:offline-watch')->expectsOutputToContain("machine={$machine->id} offline=0")->assertSuccessful();
        $this->assertSame(0, $alerts->count());
        $this->travel(901)->seconds();
        $this->artisan('relay:offline-watch')->assertSuccessful();
        $this->assertSame(1, $alerts->count());
        $this->travel(59)->minutes();
        $this->artisan('relay:offline-watch')->assertSuccessful();
        $this->assertSame(1, $alerts->count());
        Log::shouldHaveReceived('warning')->with('machine.offline_alert', \Mockery::type('array'))->once();
        $this->travel(1)->minute();
        $this->artisan('relay:offline-watch')->assertSuccessful();
        $this->assertSame(2, $alerts->count());
    }

    public function test_overdue_observation_is_per_open_obligation_even_when_machine_is_fresh(): void
    {
        $machine = $this->enableRelay($this->makeMachine('watch'));
        foreach (['RL000001', 'RL000002', 'RL000003'] as $code) {
            $row = RelayRevocation::record($machine->id, $code, null, RelayRevocation::REASON_DELETED);
        }
        $row->forceFill(['confirmed_at' => now()])->save();
        $this->travel(16)->minutes();
        $machine->forceFill(['last_seen_at' => now()->timestamp])->save();
        RelayRevocation::record($machine->id, 'RL000004', null, RelayRevocation::REASON_DELETED);
        $this->artisan('relay:offline-watch')->expectsOutputToContain('overdue=2 observations=2')->assertSuccessful();
        $this->artisan('relay:offline-watch')->expectsOutputToContain('overdue=2 observations=0')->assertSuccessful();
        $this->assertSame(2, RelayAuditLog::where('action', 'revocation.unconfirmed_overdue')->count());
        $this->assertSame(3, RelayRevocation::whereNull('confirmed_at')->count());
    }
}
