<?php

namespace Tests\Feature\Log3;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Log3\BrowseHash;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * R2-P2-060 regression coverage for BrowseLogIngest:
 *  - F-P-22-20 dest shape must match kind; control bytes / '|' / breaks refused
 *  - F-P-22-21 the (node, hour) sequence is serialized on a lock row;
 *    a duplicate re-push is acked, never a unique-key 500
 *  - F-P-22-22 dictionary identity is (dest, kind): the same dest string
 *    under both kinds lands in two dictionary rows with separate facts
 */
class R2P2060BrowseIngestTest extends TestCase
{
    use RefreshDatabase;

    private ServerMachine $machine;
    private Server $node;
    private int $hour;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-11T12:00:00Z'));
        $this->hour = CarbonImmutable::parse('2026-12-11T09:00:00Z')->timestamp;
        $this->machine = ServerMachine::query()->create([
            'name' => 'r2-060 machine', 'token' => 'r2-060-token', 'is_active' => true,
        ]);
        $this->node = Server::query()->create([
            'name' => 'r2-060 node', 'type' => 'vless', 'host' => 'node.example.test',
            'port' => '443', 'server_port' => 443, 'group_ids' => [], 'show' => 1,
            'enabled' => true, 'rate' => 1,
        ]);
        $this->node->forceFill(['machine_id' => $this->machine->id])->save();
        config(['log3.browse_nodes' => [
            ['node_id' => $this->node->id, 'enabled_at' => '2026-12-08 00:00:00'],
        ]]);
    }

    private function row(int $u, string $d, int $k = 0, int $f = 60, int $l = 120): array
    {
        return ['u' => $u, 'd' => $d, 'k' => $k, 'f' => $f, 'l' => $l];
    }

    private function batch(array $rows, ?int $hour = null): array
    {
        return [
            'machine_id' => $this->machine->id,
            'token' => $this->machine->token,
            'node_id' => $this->node->id,
            'hour_start_utc' => $hour ?? $this->hour,
            'part_no' => 1,
            'total_parts' => 1,
            'total_rows' => count($rows),
            'full_sha256' => BrowseHash::forRows($rows),
            'part_sha256' => BrowseHash::forRows($rows),
            'rows' => $rows,
        ];
    }

    private function postBatch(array $payload)
    {
        return $this->postJson('/api/v2/diagnostics/browse-log/batches', $payload);
    }

    public function test_dest_with_separator_control_or_break_is_rejected_and_nothing_is_stored(): void
    {
        foreach (["bad|dest.example", "bad\ndest.example", "bad\tdest.example", 'bad dest.example'] as $dest) {
            $rows = [$this->row(42, $dest)];
            $this->postBatch($this->batch($rows))
                ->assertStatus(422)->assertJsonPath('reason', 'invalid_rows');
        }
        $this->assertDatabaseCount('browse_dests', 0);
        $this->assertDatabaseCount('browse_facts', 0);
        $this->assertDatabaseCount('browse_stage_rows', 0);
    }

    public function test_dest_shape_must_match_its_kind(): void
    {
        // IP literal declared as a domain row.
        $this->postBatch($this->batch([$this->row(42, '203.0.113.7', 0)]))
            ->assertStatus(422)->assertJsonPath('reason', 'invalid_rows');
        // Domain declared as an ip:port row.
        $this->postBatch($this->batch([$this->row(42, 'a.example', 1)]))
            ->assertStatus(422)->assertJsonPath('reason', 'invalid_rows');
        // Out-of-range port.
        $this->postBatch($this->batch([$this->row(42, '203.0.113.7:70000', 1)]))
            ->assertStatus(422)->assertJsonPath('reason', 'invalid_rows');
        // Not a destination at all.
        $this->postBatch($this->batch([$this->row(42, 'not a host!!', 0)]))
            ->assertStatus(422)->assertJsonPath('reason', 'invalid_rows');
        $this->assertDatabaseCount('browse_dests', 0);

        // The two legitimate shapes are admitted.
        $this->postBatch($this->batch([$this->row(42, 'a.example', 0)]))
            ->assertOk()->assertJsonPath('status', 'applied');
        $this->postBatch($this->batch([$this->row(42, '203.0.113.7:8443', 1)], $this->hour + 3600))
            ->assertOk()->assertJsonPath('status', 'applied');
        $this->assertDatabaseCount('browse_dests', 2);
    }

    public function test_apply_keys_dictionary_by_dest_and_kind(): void
    {
        // Drive apply() directly (it is the unit under audit): legacy or
        // pre-F-P-22-20 data can carry the same dest string under both
        // kinds, and apply() must give each kind its own dictionary row
        // instead of merging the second fact into the first kind's row.
        $ingest = app(\App\Services\Log3\BrowseLogIngest::class);
        $apply = new \ReflectionMethod($ingest, 'apply');
        $apply->setAccessible(true);
        $rows = [
            $this->row(9, '198.51.100.9', 1, 5, 15),
            $this->row(9, '198.51.100.9', 0, 25, 35),
        ];
        $apply->invoke($ingest, $this->machine, $this->node->id, $this->hour,
            2, BrowseHash::forRows($rows), $rows, CarbonImmutable::now('UTC'));

        $dests = DB::table('browse_dests')->where('dest', '198.51.100.9')
            ->orderBy('kind')->get(['id', 'kind']);
        $this->assertCount(2, $dests);
        $byKind = $dests->keyBy('kind');
        $facts = DB::table('browse_facts')->where('hour_ts', $this->hour)
            ->get(['dest_id', 'first_off'])->keyBy('first_off');
        $this->assertSame((int) $byKind[1]->id, (int) $facts[5]->dest_id);
        $this->assertSame((int) $byKind[0]->id, (int) $facts[25]->dest_id);
    }

    public function test_duplicate_repush_is_acked_under_the_serialization_lock(): void
    {
        $rows = [$this->row(42, 'a.example', 0, 60, 120)];
        $payload = $this->batch($rows);
        $this->postBatch($payload)->assertOk()->assertJsonPath('status', 'applied');
        $this->assertDatabaseHas('browse_ingest_locks', [
            'node_id' => $this->node->id, 'hour_ts' => $this->hour,
        ]);
        $this->postBatch($payload)->assertOk()->assertJsonPath('status', 'duplicate');
        $this->assertDatabaseCount('browse_facts', 1);
        $this->assertDatabaseCount('browse_ingest_log', 1);
    }
}
