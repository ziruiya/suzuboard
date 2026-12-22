<?php

namespace Tests\Feature\Relay;

use App\Models\RelayRule;
use App\Models\RelayRuleStat;
use App\Models\RelayTrafficBatch;
use App\Services\Relay\RelayConfigService;
use App\Services\Relay\RelayRuleService;
use App\Services\Relay\RelayTrafficService;
use App\Services\Relay\RelayValidationException;

/**
 * R2-P2-067 (audit P-29, P2 x3):
 *  - F-P-29-01 stale failure ACKs must not overwrite the applied view
 *  - F-P-29-12 the port-occupancy layer must take the machine row lock
 *    itself and run claim sync inside a transaction
 *  - F-P-29-20 ingest period duration/future bounds + overflow-safe
 *    pro-rata splitting
 */
class R2P2067P29FixTest extends RelayTestCase
{
    public function test_stale_failed_ack_does_not_overwrite_applied_state(): void
    {
        $config = app(RelayConfigService::class);
        $machine = $this->enableRelay($this->makeMachine('M1'));
        $rule = app(RelayRuleService::class)->create($machine, $this->manualRule());
        $v1 = $config->latestForAgent($machine->fresh());
        $this->assertTrue($config->handleAck($machine->fresh(), $v1['version'], $v1['hash'], true));

        $config->publish($machine->fresh());
        $v2 = $config->latestForAgent($machine->fresh());
        $this->assertTrue($config->handleAck($machine->fresh(), $v2['version'], $v2['hash'], true));
        $this->assertSame(RelayRule::STATUS_APPLIED, $rule->fresh()->status);
        $this->assertNull($machine->fresh()->relay_last_error);

        // Late failure ACK for the superseded v1: audit-only, moves nothing.
        $this->assertTrue($config->handleAck($machine->fresh(), $v1['version'], $v1['hash'], false, 'late failure'));
        $this->assertNull($machine->fresh()->relay_last_error);
        $this->assertSame($v2['version'], (int) $machine->fresh()->relay_applied_version);
        $this->assertSame(RelayRule::STATUS_APPLIED, $rule->fresh()->status);

        // Late hash-mismatch ACK for v1: same guard.
        $this->assertFalse($config->handleAck($machine->fresh(), $v1['version'], str_repeat('0', 64), true));
        $this->assertNull($machine->fresh()->relay_last_error);
        $this->assertSame($v2['version'], (int) $machine->fresh()->relay_applied_version);
        $this->assertSame(RelayRule::STATUS_APPLIED, $rule->fresh()->status);
    }

    public function test_current_failed_ack_still_records_error(): void
    {
        $config = app(RelayConfigService::class);
        $machine = $this->enableRelay($this->makeMachine('M1'));
        $rule = app(RelayRuleService::class)->create($machine, $this->manualRule());
        $v1 = $config->latestForAgent($machine->fresh());

        $this->assertTrue($config->handleAck($machine->fresh(), $v1['version'], $v1['hash'], false, 'boom'));
        $this->assertSame('boom', $machine->fresh()->relay_last_error);
        $this->assertSame(RelayRule::STATUS_UNKNOWN, $rule->fresh()->status);

        // Current-version hash mismatch still records its error.
        $this->assertFalse($config->handleAck($machine->fresh(), $v1['version'], str_repeat('1', 64), true));
        $this->assertSame('ack hash mismatch for v' . $v1['version'], $machine->fresh()->relay_last_error);
    }

    public function test_occupancy_layer_takes_machine_lock_itself(): void
    {
        $source = file_get_contents(app_path('Services/Relay/RelayRuleService.php'));

        $start = strpos($source, 'function assertClaimsAvailable');
        $this->assertNotFalse($start);
        $body = substr($source, $start, strpos($source, "\n    private function ", $start) - $start);
        $lockPos = strpos($body, 'ServerMachine::whereKey');
        $this->assertNotFalse($lockPos, 'assertClaimsAvailable must lock the machine row itself');
        $this->assertStringContainsString('lockForUpdate', substr($body, $lockPos, 120));
        $this->assertLessThan(strpos($body, 'RelayPortClaim::where'), $lockPos);

        $start = strpos($source, 'function syncClaims');
        $this->assertNotFalse($start);
        $body = substr($source, $start, strpos($source, "\n}", $start) - $start);
        $this->assertStringContainsString('DB::transaction', $body);
    }

    public function test_port_conflict_still_rejected(): void
    {
        $machine = $this->enableRelay($this->makeMachine('M1'));
        $service = app(RelayRuleService::class);
        $service->create($machine, $this->manualRule());
        $this->expectException(RelayValidationException::class);
        $service->create($machine->fresh(), $this->manualRule(['name' => '第二条']));
    }

    public function test_overlong_period_rejected_and_not_booked(): void
    {
        $machine = $this->enableRelay($this->makeMachine('M1'));
        $rule = app(RelayRuleService::class)->create($machine, $this->manualRule());
        $start = (int) strtotime('2026-11-24 10:00:00 UTC');
        $result = app(RelayTrafficService::class)->ingest($machine->fresh(), [[
            'rule_code' => $rule->rule_code, 'boot_id' => 'boot-1', 'seq' => 1,
            'period_start' => $start, 'period_end' => $start + 5 * 366 * 86400,
            'bytes_in' => 1000, 'bytes_out' => 2000, 'connections' => 1,
        ]]);
        $this->assertSame(0, $result['accepted']);
        $this->assertSame(1, $result['rejected']);
        $this->assertSame('period_too_long', $result['rejected_batches'][0]['reason']);
        $this->assertSame(0, RelayTrafficBatch::count());
        $this->assertSame(0, RelayRuleStat::count());
    }

    public function test_future_period_rejected_and_not_booked(): void
    {
        $machine = $this->enableRelay($this->makeMachine('M1'));
        $rule = app(RelayRuleService::class)->create($machine, $this->manualRule());
        $now = now()->timestamp;
        $result = app(RelayTrafficService::class)->ingest($machine->fresh(), [[
            'rule_code' => $rule->rule_code, 'boot_id' => 'boot-1', 'seq' => 1,
            'period_start' => $now - 300, 'period_end' => $now + 86400,
            'bytes_in' => 1000, 'bytes_out' => 2000, 'connections' => 1,
        ]]);
        $this->assertSame(0, $result['accepted']);
        $this->assertSame(1, $result['rejected']);
        $this->assertSame('period_in_future', $result['rejected_batches'][0]['reason']);
        $this->assertSame(0, RelayTrafficBatch::count());
        $this->assertSame(0, RelayRuleStat::count());
    }

    public function test_huge_bytes_split_exactly_across_day_boundary(): void
    {
        $machine = $this->enableRelay($this->makeMachine('M1'));
        $rule = app(RelayRuleService::class)->create($machine, $this->manualRule());
        $bytes = 4611686018427387903; // 2^62 - 1: bytes * segLen overflows int in the old formula
        $start = (int) strtotime('2026-11-24 23:00:00 UTC');
        $end = (int) strtotime('2026-11-25 01:00:00 UTC'); // exactly half / half
        $result = app(RelayTrafficService::class)->ingest($machine->fresh(), [[
            'rule_code' => $rule->rule_code, 'boot_id' => 'boot-9', 'seq' => 7,
            'period_start' => $start, 'period_end' => $end,
            'bytes_in' => $bytes, 'bytes_out' => 3600,
        ]]);
        $this->assertSame(1, $result['accepted']);
        $half = intdiv($bytes, 2);
        $d24 = RelayRuleStat::where('rule_id', $rule->id)->where('record_type', 'd')
            ->where('record_at', (int) strtotime('2026-11-24 00:00:00 UTC'))->first();
        $d25 = RelayRuleStat::where('rule_id', $rule->id)->where('record_type', 'd')
            ->where('record_at', (int) strtotime('2026-11-25 00:00:00 UTC'))->first();
        $this->assertSame($half, (int) $d24->u);
        $this->assertSame($bytes - $half, (int) $d25->u);
        $month = RelayRuleStat::where('rule_id', $rule->id)->where('record_type', 'm')
            ->where('record_at', (int) strtotime('2026-11-01 00:00:00 UTC'))->first();
        $this->assertSame($bytes, (int) $month->u);
    }

    public function test_normal_period_still_accepted(): void
    {
        $machine = $this->enableRelay($this->makeMachine('M1'));
        $rule = app(RelayRuleService::class)->create($machine, $this->manualRule());
        $now = now()->timestamp;
        $result = app(RelayTrafficService::class)->ingest($machine->fresh(), [[
            'rule_code' => $rule->rule_code, 'boot_id' => 'boot-1', 'seq' => 1,
            'period_start' => $now - 600, 'period_end' => $now,
            'bytes_in' => 100, 'bytes_out' => 200, 'connections' => 1,
        ]]);
        $this->assertSame(1, $result['accepted']);
        $this->assertSame(0, $result['rejected']);
    }
}
