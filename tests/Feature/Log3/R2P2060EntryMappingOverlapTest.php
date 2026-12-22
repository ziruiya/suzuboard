<?php

namespace Tests\Feature\Log3;

use App\Services\Log3\EntryMappingResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * R2-P2-060 / F-P-22-29: register() must refuse a new active mapping that
 * overlaps an existing active mapping on node set x effective period —
 * such a mapping makes resolve() answer multiple_mappings for every
 * shared node in the overlap. Non-overlapping registrations (disjoint
 * nodes, or disjoint periods for the same node) stay admissible, and
 * resolve() keeps reporting pre-existing (legacy) overlaps as ambiguous.
 */
class R2P2060EntryMappingOverlapTest extends TestCase
{
    use RefreshDatabase;

    private EntryMappingResolver $mappings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mappings = app(EntryMappingResolver::class);
        $this->mappings->register($this->data([901], '2026-12-01 09:00:00', '2026-12-01 12:00:00', 'entry-v1'));
    }

    private function data(array $nodes, string $from, ?string $to, string $version): array
    {
        return [
            'mapping_version' => $version,
            'entry_kind' => 'relay_machine',
            'machine_id' => null,
            'group_key' => 'A',
            'alias_set' => ['node_ids' => $nodes],
            'effective_from' => $from,
            'effective_to' => $to,
        ];
    }

    public function test_overlapping_registration_is_refused_and_not_stored(): void
    {
        try {
            $this->mappings->register($this->data([901, 902], '2026-12-01 11:00:00', null, 'entry-v2'));
            $this->fail('overlapping registration was accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('mapping', $e->errors());
        }
        $this->assertDatabaseCount('log3_entry_mappings', 1);
    }

    public function test_disjoint_nodes_and_disjoint_periods_are_admitted(): void
    {
        $otherNode = $this->mappings->register($this->data([902], '2026-12-01 10:00:00', null, 'entry-v2'));
        $this->assertSame('active', $otherNode->status);

        $laterPeriod = $this->mappings->register($this->data([901], '2026-12-01 12:00:00', null, 'entry-v3'));
        $this->assertSame('active', $laterPeriod->status);
        $this->assertDatabaseCount('log3_entry_mappings', 3);
    }

    public function test_retired_mapping_no_longer_blocks_registration(): void
    {
        $first = DB::table('log3_entry_mappings')->first();
        $this->assertTrue($this->mappings->retire((int) $first->id));

        $replacement = $this->mappings->register($this->data([901], '2026-12-01 10:00:00', null, 'entry-v2'));
        $this->assertSame('active', $replacement->status);
    }

    public function test_resolve_still_reports_legacy_overlap_as_ambiguous(): void
    {
        // Pre-existing overlap written before the guard (direct insert,
        // as legacy data would stand): resolve() must keep flagging it.
        DB::table('log3_entry_mappings')->insert([
            'mapping_version' => 'legacy-v0',
            'entry_kind' => 'seller_entry',
            'machine_id' => null,
            'group_key' => 'B',
            'alias_set' => json_encode(['node_ids' => [901]]),
            'effective_from' => '2026-12-01 10:00:00',
            'effective_to' => null,
            'status' => 'active',
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:00',
        ]);
        $resolution = $this->mappings->resolve(901, '2026-12-01 11:00:00', 7, 10);
        $this->assertNull($resolution['mapping']);
        $this->assertSame('multiple_mappings', $resolution['reason']);
    }
}
