<?php

namespace Tests\Feature\Log3;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Log3\BrowseHash;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Log3BrowseLogTest extends TestCase
{
    use RefreshDatabase;

    private ServerMachine $machine;
    private ServerMachine $otherMachine;
    private Server $node;
    private Server $otherNode;
    private CarbonImmutable $now;
    private int $hour;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-12-11T12:00:00Z');
        $this->travelTo($this->now);
        $this->hour = CarbonImmutable::parse('2026-12-11T09:00:00Z')->timestamp;

        $this->machine = ServerMachine::query()->create([
            'name' => 'browse machine', 'token' => 'fixture-' . bin2hex(random_bytes(16)), 'is_active' => true,
        ]);
        $this->otherMachine = ServerMachine::query()->create([
            'name' => 'other machine', 'token' => 'fixture-' . bin2hex(random_bytes(16)), 'is_active' => true,
        ]);
        $this->node = $this->makeNode($this->machine, 'browse node');
        $this->otherNode = $this->makeNode($this->otherMachine, 'other node');
        // P2-2: both fixture nodes are on the LOG3_BROWSE_NODES
        // whitelist, as the rollout would register them.
        config(['log3.browse_nodes' => [
            ['node_id' => $this->node->id, 'enabled_at' => '2026-12-08 00:00:00'],
            ['node_id' => $this->otherNode->id, 'enabled_at' => '2026-12-08 00:00:00'],
        ]]);
    }

    private function makeNode(ServerMachine $machine, string $name): Server
    {
        $node = Server::query()->create([
            'name' => $name, 'type' => 'vless', 'host' => 'node.example.test',
            'port' => '443', 'server_port' => 443, 'group_ids' => [], 'show' => 1,
            'enabled' => true, 'rate' => 1,
        ]);
        $node->forceFill(['machine_id' => $machine->id])->save();

        return $node;
    }

    private function row(int $u, string $d, int $k = 0, int $f = 60, int $l = 120): array
    {
        return ['u' => $u, 'd' => $d, 'k' => $k, 'f' => $f, 'l' => $l];
    }

    /**
     * Build a valid batch payload for one part of a full row set.
     *
     * @param list<array> $allRows the complete lite row set of the hour
     * @param list<array> $partRows the rows carried by this part
     */
    private function batch(Server $node, int $hour, array $allRows, array $partRows,
        int $partNo = 1, ?int $totalParts = null, ?ServerMachine $machine = null): array
    {
        return [
            'machine_id' => ($machine ?? $this->machine)->id,
            'token' => ($machine ?? $this->machine)->token,
            'node_id' => $node->id,
            'hour_start_utc' => $hour,
            'part_no' => $partNo,
            'total_parts' => $totalParts ?? 1,
            'total_rows' => count($allRows),
            'full_sha256' => BrowseHash::forRows($allRows),
            'part_sha256' => BrowseHash::forRows($partRows),
            'rows' => $partRows,
        ];
    }

    private function postBatch(array $payload)
    {
        return $this->postJson('/api/v2/diagnostics/browse-log/batches', $payload);
    }

    // SS5.3 case 1: a partial first push must never be applied; once the
    // set completes it lands whole.
    public function test_partial_part_stages_without_applying_then_completes(): void
    {
        $rows = [$this->row(42, 'a.example'), $this->row(42, 'b.example'), $this->row(7, 'c.example')];
        $this->postBatch($this->batch($this->node, $this->hour, $rows, [$rows[0]], 1, 2))
            ->assertOk()->assertJsonPath('status', 'staged');
        $this->assertDatabaseCount('browse_facts', 0);
        $this->assertDatabaseCount('browse_ingest_log', 0);
        $this->assertDatabaseCount('browse_stage_rows', 1);

        $this->postBatch($this->batch($this->node, $this->hour, $rows, [$rows[1], $rows[2]], 2, 2))
            ->assertOk()->assertJsonPath('status', 'applied');
        $this->assertDatabaseCount('browse_facts', 3);
        $this->assertDatabaseCount('browse_stage_rows', 0);
        $this->assertDatabaseCount('browse_stage_parts', 0);
        $this->assertDatabaseHas('browse_ingest_log', [
            'node_id' => $this->node->id, 'hour_ts' => $this->hour,
            'row_count' => 3, 'payload_sha' => BrowseHash::forRows($rows),
        ]);
    }

    // SS5.3 case 2 + cross-node merge: two nodes reporting the same
    // user/hour/dest merge into one fact row (offsets widen).
    public function test_multi_part_applies_and_cross_node_merge(): void
    {
        DB::enableQueryLog();
        $rowsA = [$this->row(42, 'shared.example', 0, 100, 200), $this->row(42, 'only-a.example')];
        $this->postBatch($this->batch($this->node, $this->hour, $rowsA, [$rowsA[0]], 1, 2))
            ->assertOk()->assertJsonPath('status', 'staged');
        $this->postBatch($this->batch($this->node, $this->hour, $rowsA, [$rowsA[1]], 2, 2))
            ->assertOk()->assertJsonPath('status', 'applied');

        $rowsB = [$this->row(42, 'shared.example', 0, 50, 900)];
        $this->postBatch($this->batch($this->otherNode, $this->hour, $rowsB, $rowsB, 1, 1, $this->otherMachine))
            ->assertOk()->assertJsonPath('status', 'applied');

        $writes = array_filter(array_column(DB::getQueryLog(), 'query'), static fn ($sql) =>
            preg_match('/^(insert|update)/i', $sql));
        DB::disableQueryLog();
        $targets = [];
        foreach ($writes as $sql) {
            if (preg_match('/^(?:insert(?:\s+or\s+\w+)?\s+into|update)\s+[`"]?(\w+)[`"]?/i', trim($sql), $m)) {
                $targets[] = strtolower($m[1]);
            }
        }
        $this->assertContains('browse_stage_rows', $targets);
        $this->assertContains('browse_facts', $targets);
        foreach ($targets as $table) {
            $this->assertStringNotContainsString('hits', $table);
        }
        // The hits column exists on both tables but is maintained by the
        // database default/merge logic: application write statements for
        // these tables must never assign it explicitly. Assert on the
        // written column list (which the positional bindings follow), not
        // on a substring of the whole statement text.
        foreach ($writes as $sql) {
            if (!preg_match('/^(?:insert(?:\s+or\s+\w+)?\s+into|update)\s+[`"]?(browse_stage_rows|browse_facts)[`"]?/i', trim($sql), $m)) {
                continue;
            }
            if (preg_match('/\(([^)]+)\)\s*values/i', $sql, $cols)) {
                $written = array_map(static fn ($c) => strtolower(trim($c, ' `"')), explode(',', $cols[1]));
                $this->assertNotContains('hits', $written);
            } elseif (preg_match('/\bset\b(.+?)(?:\bwhere\b|$)/is', $sql, $set)) {
                $this->assertDoesNotMatchRegularExpression('/(^|,)\s*`?hits`?\s*=/i', $set[1]);
            }
        }
        $this->assertDatabaseCount('browse_dests', 2);
        $fact = DB::table('browse_facts')->join('browse_dests', 'browse_dests.id', '=', 'browse_facts.dest_id')
            ->where('browse_dests.dest', 'shared.example')->first();
        $this->assertSame(50, (int) $fact->first_off);
        $this->assertSame(900, (int) $fact->last_off);
        $this->assertDatabaseCount('browse_facts', 2);
    }

    // SS5.3 case 3: same-fingerprint re-push is a duplicate ack and
    // changes nothing.
    public function test_duplicate_repush_is_idempotent(): void
    {
        $rows = [$this->row(42, 'a.example', 0, 60, 120)];
        $payload = $this->batch($this->node, $this->hour, $rows, $rows);
        $this->postBatch($payload)->assertOk()->assertJsonPath('status', 'applied');
        $this->postBatch($payload)->assertOk()->assertJsonPath('status', 'duplicate');
        $this->assertDatabaseCount('browse_facts', 1);
        $this->assertDatabaseHas('browse_facts', ['user_id' => 42, 'first_off' => 60, 'last_off' => 120]);
        $this->assertDatabaseCount('browse_ingest_log', 1);
    }

    // SS5.3 case 4: a differing re-push is refused as a dispute, with
    // an audit trail, and the applied facts do not move.
    public function test_conflicting_repush_is_dispute_and_facts_unchanged(): void
    {
        $rows = [$this->row(42, 'a.example', 0, 60, 120)];
        $this->postBatch($this->batch($this->node, $this->hour, $rows, $rows))
            ->assertOk()->assertJsonPath('status', 'applied');

        $other = [$this->row(42, 'a.example', 0, 60, 121)];
        $this->postBatch($this->batch($this->node, $this->hour, $other, $other))
            ->assertStatus(409)->assertJsonPath('status', 'dispute');
        $this->assertDatabaseHas('browse_facts', ['user_id' => 42, 'first_off' => 60, 'last_off' => 120]);
        $audit = DB::table('log3_access_audit')->where('action', 'ingest')
            ->where('target_type', 'browse_hour')->orderByDesc('id')->first();
        $scope = json_decode($audit->scope, true);
        $this->assertSame('dispute', $scope['outcome']);
        $this->assertSame(BrowseHash::forRows($rows), $scope['applied_sha']);
        $this->assertSame(BrowseHash::forRows($other), $scope['declared_sha']);
    }

    // SS5.3 case 5: repair deletes the merged hour, requests ride the
    // next ack, re-pushes rebuild the hour, and an unrepairable report
    // clears a request with an audit trail.
    public function test_repair_command_rebuilds_hour(): void
    {
        $rowsA = [$this->row(42, 'shared.example', 0, 100, 200)];
        $rowsB = [$this->row(42, 'shared.example', 0, 50, 900), $this->row(9, 'b.example')];
        $this->postBatch($this->batch($this->node, $this->hour, $rowsA, $rowsA))->assertOk();
        $this->postBatch($this->batch($this->otherNode, $this->hour, $rowsB, $rowsB, 1, 1, $this->otherMachine))->assertOk();
        $this->assertDatabaseCount('browse_facts', 2);

        $this->artisan('log3:browse-repair-hour', ['hour' => (string) $this->hour, '--by' => 'tester', '--force' => true])
            ->assertExitCode(0);
        $this->assertDatabaseCount('browse_facts', 0);
        $this->assertDatabaseCount('browse_ingest_log', 0);
        $this->assertDatabaseCount('browse_repair_requests', 2);

        // The next ack to node A carries the pending repair for the hour.
        $laterHour = $this->hour + 3600;
        $laterRows = [$this->row(42, 'later.example')];
        $response = $this->postBatch($this->batch($this->node, $laterHour, $laterRows, $laterRows));
        $response->assertOk()->assertJsonPath('status', 'applied');
        $this->assertContains($this->hour, $response->json('pending_repairs'));

        // Both nodes re-export; facts rebuild to the original merge.
        $this->postBatch($this->batch($this->node, $this->hour, $rowsA, $rowsA))
            ->assertOk()->assertJsonPath('status', 'applied');
        $this->assertDatabaseMissing('browse_repair_requests', ['node_id' => $this->node->id, 'hour_ts' => $this->hour]);
        $this->postBatch($this->batch($this->otherNode, $this->hour, $rowsB, $rowsB, 1, 1, $this->otherMachine))
            ->assertOk()->assertJsonPath('status', 'applied');
        $this->assertDatabaseCount('browse_repair_requests', 0);
        $fact = DB::table('browse_facts')->join('browse_dests', 'browse_dests.id', '=', 'browse_facts.dest_id')
            ->where('browse_dests.dest', 'shared.example')->first();
        $this->assertSame(50, (int) $fact->first_off);
        $this->assertSame(900, (int) $fact->last_off);

        // Unrepairable path: repair again, node A reports the hour gone.
        $this->artisan('log3:browse-repair-hour', ['hour' => (string) $this->hour, '--by' => 'tester', '--force' => true])->assertExitCode(0);
        $this->assertDatabaseCount('browse_repair_requests', 2);
        $this->postJson('/api/v2/diagnostics/browse-log/batches', [
            'machine_id' => $this->machine->id, 'token' => $this->machine->token,
            'node_id' => $this->node->id, 'repair_unavailable' => [$this->hour],
        ])->assertOk()->assertJsonPath('status', 'repair_noted');
        $this->assertDatabaseMissing('browse_repair_requests', ['node_id' => $this->node->id, 'hour_ts' => $this->hour]);
        $this->assertDatabaseHas('browse_repair_requests', ['node_id' => $this->otherNode->id, 'hour_ts' => $this->hour]);
        $audit = DB::table('log3_access_audit')->where('action', 'ingest')
            ->where('target_id', $this->node->id . ':' . $this->hour)->orderByDesc('id')->first();
        $this->assertSame('repair_unavailable', json_decode($audit->scope, true)['outcome']);
    }

    public function test_repair_command_refuses_without_force(): void
    {
        $rowsA = [$this->row(42, 'shared.example', 0, 100, 200)];
        $this->postBatch($this->batch($this->node, $this->hour, $rowsA, $rowsA))->assertOk();
        $this->assertDatabaseCount('browse_facts', 1);
        $this->assertDatabaseCount('browse_ingest_log', 1);

        $this->artisan('log3:browse-repair-hour', ['hour' => (string) $this->hour, '--by' => 'tester'])
            ->assertExitCode(1);

        $this->assertDatabaseCount('browse_facts', 1);
        $this->assertDatabaseCount('browse_ingest_log', 1);
        $this->assertDatabaseCount('browse_repair_requests', 0);
    }

    public function test_part_sha_mismatch_rejected_and_nothing_staged(): void
    {
        $rows = [$this->row(42, 'a.example')];
        $payload = $this->batch($this->node, $this->hour, $rows, $rows);
        $payload['rows'] = [$this->row(42, 'tampered.example')];
        $this->postBatch($payload)->assertStatus(422)->assertJsonPath('reason', 'part_sha_mismatch');
        $this->assertDatabaseCount('browse_stage_parts', 0);
        $this->assertDatabaseCount('browse_stage_rows', 0);
        $this->assertDatabaseCount('browse_facts', 0);
    }

    public function test_assembled_fingerprint_mismatch_voids_staging(): void
    {
        $rows = [$this->row(42, 'a.example'), $this->row(42, 'b.example')];
        $payload = $this->batch($this->node, $this->hour, $rows, $rows);
        $payload['full_sha256'] = BrowseHash::forRows([$this->row(42, 'zzz.example')]);
        // total_rows stays 2 and part sha is honest; only the declared
        // full-set fingerprint is wrong, so assembly verification fails.
        $this->postBatch($payload)->assertStatus(422)
            ->assertJsonPath('reason', 'assembled_fingerprint_mismatch');
        $this->assertDatabaseCount('browse_stage_parts', 0);
        $this->assertDatabaseCount('browse_stage_rows', 0);
        $this->assertDatabaseCount('browse_facts', 0);
        $this->assertDatabaseCount('browse_ingest_log', 0);
    }

    public function test_totals_mismatch_first_part_is_authoritative(): void
    {
        $rows = [$this->row(42, 'a.example'), $this->row(42, 'b.example')];
        $this->postBatch($this->batch($this->node, $this->hour, $rows, [$rows[0]], 1, 2))
            ->assertOk()->assertJsonPath('status', 'staged');
        $bad = $this->batch($this->node, $this->hour, $rows, [$rows[1]], 2, 2);
        $bad['total_rows'] = 99;
        $this->postBatch($bad)->assertStatus(422)->assertJsonPath('reason', 'totals_mismatch');
        $this->assertDatabaseCount('browse_stage_parts', 1);
        // The honest second part still completes the hour afterwards.
        $this->postBatch($this->batch($this->node, $this->hour, $rows, [$rows[1]], 2, 2))
            ->assertOk()->assertJsonPath('status', 'applied');
    }

    public function test_duplicate_part_idempotent_and_conflicting_part_disputed(): void
    {
        $rows = [$this->row(42, 'a.example'), $this->row(42, 'b.example')];
        $part1 = $this->batch($this->node, $this->hour, $rows, [$rows[0]], 1, 2);
        $this->postBatch($part1)->assertOk()->assertJsonPath('status', 'staged');
        $this->postBatch($part1)->assertOk()->assertJsonPath('status', 'staged');
        $this->assertDatabaseCount('browse_stage_parts', 1);
        $this->assertDatabaseCount('browse_stage_rows', 1);

        $conflict = $this->batch($this->node, $this->hour, $rows, [$this->row(42, 'other.example')], 1, 2);
        $this->postBatch($conflict)->assertStatus(409)->assertJsonPath('reason', 'part_sha_conflict');
        $this->assertDatabaseCount('browse_stage_rows', 1);
        $this->assertDatabaseCount('browse_facts', 0);
    }

    public function test_node_ownership_rejected(): void
    {
        $rows = [$this->row(42, 'a.example')];
        // Machine A's credentials, machine B's node id.
        $payload = $this->batch($this->otherNode, $this->hour, $rows, $rows, 1, 1, $this->machine);
        $this->postBatch($payload)->assertStatus(403)
            ->assertJsonPath('reason', 'node_not_owned_by_machine');
        $this->assertDatabaseCount('browse_stage_parts', 0);
        $this->assertDatabaseCount('browse_facts', 0);
        $audit = DB::table('log3_access_audit')->where('target_type', 'browse_hour')->latest('id')->first();
        $this->assertSame('denied_node_ownership', json_decode($audit->scope, true)['outcome']);
    }

    // P2-2 (review 2026-12-11): ingest admits only nodes on the
    // LOG3_BROWSE_NODES whitelist -- the panel-side second gate next
    // to machine ownership. A node that belongs to the machine but
    // is not listed is refused wholesale (batch and repair report
    // alike) with an audit row; listing it admits it again.
    public function test_node_not_whitelisted_rejected_with_audit(): void
    {
        config(['log3.browse_nodes' => [
            ['node_id' => $this->otherNode->id, 'enabled_at' => '2026-12-08 00:00:00'],
        ]]);
        $rows = [$this->row(42, 'a.example')];
        $this->postBatch($this->batch($this->node, $this->hour, $rows, $rows))
            ->assertStatus(403)->assertJsonPath('reason', 'node_not_whitelisted');
        $this->assertDatabaseCount('browse_stage_parts', 0);
        $this->assertDatabaseCount('browse_stage_rows', 0);
        $this->assertDatabaseCount('browse_facts', 0);
        $this->assertDatabaseCount('browse_ingest_log', 0);
        $audit = DB::table('log3_access_audit')->where('target_type', 'browse_hour')->latest('id')->first();
        $this->assertSame('denied_node_not_whitelisted', json_decode($audit->scope, true)['outcome']);

        // Repair reports from an unlisted node are refused too.
        $this->postJson('/api/v2/diagnostics/browse-log/batches', [
            'machine_id' => $this->machine->id, 'token' => $this->machine->token,
            'node_id' => $this->node->id, 'repair_unavailable' => [$this->hour],
        ])->assertStatus(403)->assertJsonPath('reason', 'node_not_whitelisted');

        // Whitelisting the node admits the very same batch.
        config(['log3.browse_nodes' => [
            ['node_id' => $this->node->id, 'enabled_at' => '2026-12-08 00:00:00'],
        ]]);
        $this->postBatch($this->batch($this->node, $this->hour, $rows, $rows))
            ->assertOk()->assertJsonPath('status', 'applied');
    }

    public function test_machine_auth_required(): void
    {
        $rows = [$this->row(42, 'a.example')];
        $payload = $this->batch($this->node, $this->hour, $rows, $rows);
        $payload['token'] = 'wrong-token';
        $this->postBatch($payload)->assertStatus(401);

        $missing = $this->batch($this->node, $this->hour, $rows, $rows);
        unset($missing['token']);
        $this->postBatch($missing)->assertStatus(401);

        $cross = $this->batch($this->node, $this->hour, $rows, $rows);
        $cross['token'] = $this->otherMachine->token;
        $this->postBatch($cross)->assertStatus(401);

        $this->machine->forceFill(['is_active' => false])->save();
        $this->postBatch($this->batch($this->node, $this->hour, $rows, $rows))->assertStatus(403);

        $this->assertDatabaseCount('browse_facts', 0);
    }

    public function test_hour_bounds_rejected(): void
    {
        $rows = [$this->row(42, 'a.example')];
        $currentHour = CarbonImmutable::parse('2026-12-11T12:00:00Z')->timestamp;
        $this->postBatch($this->batch($this->node, $currentHour, $rows, $rows))
            ->assertStatus(422)->assertJsonPath('reason', 'hour_not_sealed');
        $oldHour = $this->now->subDays(31)->timestamp; // beyond the 30d retention default (2026-12-16 ruling)
        $this->postBatch($this->batch($this->node, $oldHour, $rows, $rows))
            ->assertStatus(422)->assertJsonPath('reason', 'hour_beyond_retention');
        $this->postBatch($this->batch($this->node, $this->hour + 60, $rows, $rows))
            ->assertStatus(422)->assertJsonPath('reason', 'hour_not_aligned');
        $this->assertDatabaseCount('browse_facts', 0);
    }

    // SS5.2 single-transaction invariant: if the fact write fails
    // mid-apply, the dictionary row and the ingest ledger row from the
    // same application must not persist, and staging must survive so
    // the hour can be applied once the fault clears.
    public function test_apply_is_atomic_when_fact_write_fails(): void
    {
        $rows = [$this->row(42, 'atomic.example')];
        $payload = $this->batch($this->node, $this->hour, $rows, $rows);

        Schema::rename('browse_facts', 'browse_facts_hidden');
        try {
            $this->postBatch($payload)->assertStatus(500);
        } finally {
            Schema::rename('browse_facts_hidden', 'browse_facts');
        }
        $this->assertDatabaseCount('browse_dests', 0);
        $this->assertDatabaseCount('browse_ingest_log', 0);
        $this->assertDatabaseCount('browse_stage_rows', 1);
        $this->assertDatabaseCount('browse_stage_parts', 1);

        // Re-sending the (already staged) part now applies cleanly.
        $this->postBatch($payload)->assertOk()->assertJsonPath('status', 'applied');
        $this->assertDatabaseCount('browse_facts', 1);
    }

    public function test_ingest_reply_omits_counts(): void
    {
        $rows = [$this->row(42, 'a.example')];
        $response = $this->postBatch($this->batch($this->node, $this->hour, $rows, $rows));
        $response->assertOk()->assertJsonPath('status', 'applied')
            ->assertJsonMissingPath('hits')->assertJsonMissingPath('browse_log_hits');
        $keys = array_keys($response->json());
        sort($keys);
        $this->assertSame(['pending_repairs', 'status'], $keys);
    }

    public function test_browse_hash_fixture_excludes_counts(): void
    {
        $rows = [
            ['u' => 7, 'd' => 'example.com', 'k' => 0, 'f' => 61, 'l' => 3599],
            ['u' => 7, 'd' => '203.0.113.7:8443', 'k' => 1, 'f' => 0, 'l' => 5],
            ['u' => 42, 'd' => 'a.example', 'k' => 0, 'f' => 600, 'l' => 700],
        ];
        $this->assertSame(
            '53e52f9799eb1f4f7fdb76a35e56d44fbb0ac27bc6e76022488270b7f6591c8c',
            BrowseHash::forRows($rows),
        );
    }
}
