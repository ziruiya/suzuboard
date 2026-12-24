<?php

namespace Tests\Feature\Log3;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Log3RetentionPurgeTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-12-11T00:00:00Z');
        $this->travelTo($this->now);
    }

    private function ts(CarbonImmutable $t): string
    {
        return $t->toDateTimeString();
    }

    private function seedAmbiguous(string $key, CarbonImmutable $createdAt): void
    {
        DB::table('log3_ambiguous_entries')->insert([
            'observation_key' => str_pad($key, 64, '0'),
            'node_id' => 1,
            'agent_generation' => 1,
            'subject_user_id' => 42,
            'entry_identifier' => 'entry-' . $key,
            'window_start_utc' => $this->ts($createdAt),
            'reason' => 'unresolved',
            'original_association_key' => json_encode(['k' => $key]),
            'created_at' => $this->ts($createdAt),
        ]);
    }

    private function seedSignal(string $key, CarbonImmutable $windowStart): void
    {
        DB::table('log3_signal_events')->insert([
            'event_key' => str_pad($key, 64, '0'),
            'entry_mapping_id' => 1,
            'mapping_version' => 'entry-v1',
            'window_start_utc' => $this->ts($windowStart),
            'signal_kind' => 'S2',
            'subject_user_id' => 42,
            'metrics' => json_encode(['x' => 1]),
            'evidence_quality' => 'HIGH',
            'created_at' => $this->ts($windowStart),
        ]);
    }

    private function seedFreeze(string $ref, CarbonImmutable $windowEnd): int
    {
        return DB::table('log3_freeze_commands')->insertGetId([
            'event_ref' => $ref,
            'entry_mapping_id' => 1,
            'entry_mapping_version' => 'entry-v1',
            'machine_id' => 1,
            'node_id' => 1,
            'user_ids' => json_encode([42]),
            'window_start_utc' => $this->ts($windowEnd->subHour()),
            'window_end_utc' => $this->ts($windowEnd),
            'reason' => 'retention test',
            'issued_by' => 'tester',
            'status' => 'uploaded',
            'created_at' => $this->ts($windowEnd),
            'updated_at' => $this->ts($windowEnd),
        ]);
    }

    private function seedSlice(int $commandId, CarbonImmutable $windowEnd, CarbonImmutable $expiresAt, int $rowCount = 10): int
    {
        return DB::table('log3_evidence_slices')->insertGetId([
            'command_id' => $commandId,
            'machine_id' => 1,
            'node_id' => 1,
            'agent_generation' => 1,
            'entry_mapping_id' => 1,
            'entry_mapping_version' => 'entry-v1',
            'window_start_utc' => $this->ts($windowEnd->subHour()),
            'window_end_utc' => $this->ts($windowEnd),
            'row_count' => $rowCount,
            'sha256' => str_repeat('a', 64),
            'freeze_reason' => 'retention test',
            'operator' => 'tester',
            'received_at' => $this->ts($windowEnd),
            'expires_at' => $this->ts($expiresAt),
        ]);
    }

    public function test_purges_only_records_strictly_older_than_retention(): void
    {
        $cutoff = $this->now->subDays(30); // 2026-11-11T00:00:00Z (retention default 30d, 2026-12-16 ruling)

        $this->seedAmbiguous('a-old', $cutoff->subSecond());
        $this->seedAmbiguous('a-edge', $cutoff);
        $this->seedAmbiguous('a-in', $cutoff->addSecond());
        $this->seedAmbiguous('a-new', $this->now->subDay());

        $this->seedSignal('s-old', $cutoff->subSecond());
        $this->seedSignal('s-edge', $cutoff);

        $freezeOldNoSlice = $this->seedFreeze('f-old-noslice', $this->now->subDays(31));
        $freezeOldSlice = $this->seedFreeze('f-old-slice', $this->now->subDays(31));
        $freezeNew = $this->seedFreeze('f-new', $this->now->subDay());
        $freezeCarrier = $this->seedFreeze('f-carrier', $this->now->subDay());

        // Old window, expiry extended far into the future: ceiling must force-expire it.
        $sliceExtended = $this->seedSlice($freezeOldSlice, $this->now->subDays(31), $this->now->addDays(10), 33);
        // F-TP-08-13: the scope number evidence_rows_under_expired is
        // defined as the sum of the force-expired slices' declared
        // row_count column (RetentionPurge::forceExpireEvidence), not a
        // physical count of log3_evidence_rows. Seed two physical rows
        // under the slice so the two readings diverge (2 vs 33): the
        // assertion below pins the declared-column reading.
        foreach (['rows-a.example', 'rows-b.example'] as $domain) {
            DB::table('log3_evidence_rows')->insert([
                'slice_id' => $sliceExtended, 'window_start_utc' => $this->ts($this->now->subDays(31)->subHour()),
                'node_id' => 1, 'user_id' => 42, 'agent_generation' => 1,
                'dest_domain' => $domain, 'dest_ip' => '203.0.113.8', 'dest_port' => 443,
                'fact_source' => 'requested_domain', 'sessions' => 1, 'established' => 1,
                'dial_fail' => 0, 'bytes_up' => 1, 'bytes_down' => 1, 'evidence_quality' => 1,
                'overflow' => false, 'omitted_count' => 0, 'category' => '',
            ]);
        }
        $this->assertSame(2, DB::table('log3_evidence_rows')->where('slice_id', $sliceExtended)->count());
        // Recent window, extended expiry: untouched.
        $sliceNew = $this->seedSlice($freezeNew, $this->now->subDay(), $this->now->addDays(10), 5);
        // Old window, expiry already in the past: left for log3:cleanup, unchanged here.
        $sliceExpired = $this->seedSlice($freezeCarrier, $this->now->subDays(31), $this->now->subDay(), 7);

        $exit = Artisan::call('log3:purge-retention');
        $this->assertSame(0, $exit);

        // Boundary: strictly older deleted, exactly-at-cutoff and newer kept.
        $this->assertSame(3, DB::table('log3_ambiguous_entries')->count());
        $this->assertSame(1, DB::table('log3_signal_events')->count());

        // Freeze commands: old one without a slice is gone; the one whose
        // slice still exists survives, as do recent commands.
        $this->assertFalse(DB::table('log3_freeze_commands')->where('id', $freezeOldNoSlice)->exists());
        $this->assertTrue(DB::table('log3_freeze_commands')->where('id', $freezeOldSlice)->exists());
        $this->assertTrue(DB::table('log3_freeze_commands')->where('id', $freezeNew)->exists());
        $this->assertTrue(DB::table('log3_freeze_commands')->where('id', $freezeCarrier)->exists());

        // Evidence ceiling applied only to the extended old slice.
        $this->assertSame($this->ts($this->now), DB::table('log3_evidence_slices')->where('id', $sliceExtended)->value('expires_at'));
        $this->assertSame($this->ts($this->now->addDays(10)), DB::table('log3_evidence_slices')->where('id', $sliceNew)->value('expires_at'));
        $this->assertSame($this->ts($this->now->subDay()), DB::table('log3_evidence_slices')->where('id', $sliceExpired)->value('expires_at'));

        // The purge wrote exactly one audit row carrying the counts.
        $audit = DB::table('log3_access_audit')->where('actor_id', 'log3:purge-retention')->get();
        $this->assertCount(1, $audit);
        $scope = json_decode($audit->first()->scope, true);
        $this->assertSame(30, $scope['retention_days']);
        $this->assertSame($this->ts($cutoff), $scope['cutoff_utc']);
        $this->assertSame(1, $scope['deleted']['log3_ambiguous_entries']);
        $this->assertSame(1, $scope['deleted']['log3_signal_events']);
        $this->assertSame(1, $scope['deleted']['log3_freeze_commands']);
        $this->assertSame(1, $scope['evidence_force_expired_slices']);
        $this->assertSame(33, $scope['evidence_rows_under_expired']);
    }

    // F-TP-08-12: the two stores age on different columns
    // (RetentionPurge::STORES: ambiguous entries on created_at, signal
    // events on window_start_utc). The main test seeds both columns to
    // the same instant, which cannot tell the columns apart; here the
    // columns diverge in both directions so a purge keyed on the wrong
    // column flips exactly one row in each pair.
    public function test_purge_ages_each_store_on_its_own_column(): void
    {
        $cutoff = $this->now->subDays(30);

        // Ambiguous: window says old, created_at says new -> kept.
        DB::table('log3_ambiguous_entries')->insert([
            'observation_key' => str_pad('amb-win-old', 64, '0'), 'node_id' => 1,
            'agent_generation' => 1, 'subject_user_id' => 42,
            'entry_identifier' => 'amb-win-old',
            'window_start_utc' => $this->ts($cutoff->subSecond()),
            'reason' => 'unresolved', 'original_association_key' => json_encode(['k' => 'amb-win-old']),
            'created_at' => $this->ts($this->now->subDay()),
        ]);
        // Ambiguous: window says new, created_at says old -> deleted.
        DB::table('log3_ambiguous_entries')->insert([
            'observation_key' => str_pad('amb-created-old', 64, '0'), 'node_id' => 1,
            'agent_generation' => 1, 'subject_user_id' => 42,
            'entry_identifier' => 'amb-created-old',
            'window_start_utc' => $this->ts($this->now->subDay()),
            'reason' => 'unresolved', 'original_association_key' => json_encode(['k' => 'amb-created-old']),
            'created_at' => $this->ts($cutoff->subSecond()),
        ]);
        // Signal: window says old, created_at says new -> deleted.
        DB::table('log3_signal_events')->insert([
            'event_key' => str_pad('sig-win-old', 64, '0'), 'entry_mapping_id' => 1,
            'mapping_version' => 'entry-v1',
            'window_start_utc' => $this->ts($cutoff->subSecond()),
            'signal_kind' => 'S2', 'subject_user_id' => 42,
            'metrics' => json_encode(['x' => 1]), 'evidence_quality' => 'HIGH',
            'created_at' => $this->ts($this->now->subDay()),
        ]);
        // Signal: window says new, created_at says old -> kept.
        DB::table('log3_signal_events')->insert([
            'event_key' => str_pad('sig-created-old', 64, '0'), 'entry_mapping_id' => 1,
            'mapping_version' => 'entry-v1',
            'window_start_utc' => $this->ts($this->now->subDay()),
            'signal_kind' => 'S2', 'subject_user_id' => 42,
            'metrics' => json_encode(['x' => 1]), 'evidence_quality' => 'HIGH',
            'created_at' => $this->ts($cutoff->subSecond()),
        ]);

        $this->assertSame(0, Artisan::call('log3:purge-retention'));

        $this->assertSame(['amb-win-old'],
            DB::table('log3_ambiguous_entries')->pluck('entry_identifier')->all());
        $this->assertSame(['sig-created-old'],
            DB::table('log3_signal_events')
                ->pluck('event_key')->map(fn ($k) => rtrim((string) $k, '0'))->all());
    }

    public function test_purge_is_idempotent(): void
    {
        $this->seedAmbiguous('a-old', $this->now->subDays(31));
        $this->seedAmbiguous('a-new', $this->now->subDay());

        $this->assertSame(0, Artisan::call('log3:purge-retention'));
        $this->assertSame(1, DB::table('log3_ambiguous_entries')->count());

        $this->assertSame(0, Artisan::call('log3:purge-retention'));
        $this->assertSame(1, DB::table('log3_ambiguous_entries')->count());

        $audits = DB::table('log3_access_audit')->where('actor_id', 'log3:purge-retention')->orderBy('id')->get();
        $this->assertCount(2, $audits);
        $second = json_decode($audits->last()->scope, true);
        $this->assertSame(0, $second['deleted']['log3_ambiguous_entries']);
        $this->assertSame(0, $second['evidence_force_expired_slices']);
    }

    public function test_retention_days_is_configurable(): void
    {
        $this->seedAmbiguous('a-4d', $this->now->subDays(4));
        $this->seedAmbiguous('a-2d', $this->now->subDays(2));

        config(['log3.retention_days' => 3]);
        $this->assertSame(0, Artisan::call('log3:purge-retention'));

        $remaining = DB::table('log3_ambiguous_entries')->pluck('entry_identifier')->all();
        $this->assertSame(['entry-a-2d'], $remaining);
    }

    public function test_days_option_overrides_config(): void
    {
        $this->seedAmbiguous('a-2d', $this->now->subDays(2));

        $this->assertSame(0, Artisan::call('log3:purge-retention', ['--days' => 1, '--force' => true]));
        $this->assertSame(0, DB::table('log3_ambiguous_entries')->count());
    }

    public function test_freeze_command_purged_once_its_slice_is_soft_deleted(): void
    {
        // P2-1 regression: the workbench deleteSlice soft-deletes the slice
        // (the row stays with deleted_at set while its evidence rows are
        // removed). A soft-deleted slice no longer holds evidence, so it
        // must not keep its freeze command alive forever.
        $freezeSoftDeleted = $this->seedFreeze('f-old-softdel', $this->now->subDays(31));
        $sliceSoftDeleted = $this->seedSlice($freezeSoftDeleted, $this->now->subDays(31), $this->now->addDays(10), 11);
        DB::table('log3_evidence_slices')->where('id', $sliceSoftDeleted)
            ->update(['deleted_at' => $this->ts($this->now->subDay())]);

        // Same-age command whose slice is still alive: the guard keeps it.
        $freezeAlive = $this->seedFreeze('f-old-alive', $this->now->subDays(31));
        $this->seedSlice($freezeAlive, $this->now->subDays(31), $this->now->addDays(10), 3);

        $this->assertSame(0, Artisan::call('log3:purge-retention'));

        $this->assertFalse(DB::table('log3_freeze_commands')->where('id', $freezeSoftDeleted)->exists());
        $this->assertTrue(DB::table('log3_freeze_commands')->where('id', $freezeAlive)->exists());

        $audit = DB::table('log3_access_audit')->where('actor_id', 'log3:purge-retention')->get();
        $this->assertCount(1, $audit);
        $scope = json_decode($audit->first()->scope, true);
        $this->assertSame(1, $scope['deleted']['log3_freeze_commands']);
    }
}
