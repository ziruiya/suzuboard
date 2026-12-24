<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\Log3\EntryMappingResolver;
use App\Services\Log3\InvestigationQuery;
use App\Services\Log3\SignalCorrelator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class Log3InvestigationController extends Controller
{
    // F-P-06-20: viewSlice returns at most this many evidence rows; the
    // response reports the full row count and a truncation flag.
    private const SLICE_ROWS_LIMIT = 1000;

    public function mappings(Request $request): JsonResponse
    {
        $mappings = DB::table('log3_entry_mappings')->orderBy('id')->get();
        // F-P-06-18: every endpoint on this controller writes to
        // log3_access_audit, including the mapping registry reads.
        $this->audit('admin', $this->adminActorId(), 'view', 'entry_mapping', '*',
            ['count' => $mappings->count()], $this->auditReason($request));

        return response()->json([
            'data' => $mappings,
        ]);
    }

    public function storeMapping(Request $request, EntryMappingResolver $mappings): JsonResponse
    {
        $validated = $request->validate([
            'mapping_version' => ['required', 'string', 'max:96'],
            'entry_kind' => ['required', Rule::in(config('log3.entry_kinds'))],
            'machine_id' => ['nullable', 'integer', 'min:1'],
            'group_key' => ['required', Rule::in(config('log3.group_keys'))],
            'alias_set' => ['required', 'array'],
            'alias_set.node_ids' => ['required', 'array', 'min:1'],
            'alias_set.node_ids.*' => ['required', 'integer', 'min:1'],
            'effective_from' => ['required', 'string'],
            'effective_to' => ['nullable', 'string'],
        ]);
        $effectiveFrom = $this->assertUtcTimestamp($validated['effective_from'], 'effective_from');
        if (!empty($validated['effective_to'])) {
            // F-P-06-19: the window must be non-empty, matching the
            // end-after-start checks in window() and issueFreeze().
            $effectiveTo = $this->assertUtcTimestamp($validated['effective_to'], 'effective_to');
            if (!$effectiveTo->gt($effectiveFrom)) {
                throw ValidationException::withMessages(['effective_to' => 'The end must be later than the start.']);
            }
        }

        $mapping = $mappings->register($validated);
        $this->audit('admin', $this->adminActorId(), 'create', 'entry_mapping', (string) $mapping->id,
            ['mapping_version' => $validated['mapping_version'], 'entry_kind' => $validated['entry_kind']],
            $this->auditReason($request));

        return response()->json(['data' => $mapping], 201);
    }

    public function retireMapping(Request $request, int $id, EntryMappingResolver $mappings): JsonResponse
    {
        abort_unless($mappings->retire($id), 404);
        $this->audit('admin', $this->adminActorId(), 'retire', 'entry_mapping', (string) $id,
            ['status' => 'retired'], $this->auditReason($request));

        return response()->json(['data' => ['id' => $id, 'status' => 'retired']]);
    }

    public function l1(int $mappingId, Request $request, InvestigationQuery $queries): JsonResponse
    {
        $this->requireMapping($mappingId);
        [$from, $to] = $this->window($request);
        $data = $queries->l1($mappingId, $from, $to);
        $this->audit('admin', $this->adminActorId(), 'view', 'investigation-l1', (string) $mappingId,
            ['window_start_utc' => $from->toDateTimeString(), 'window_end_utc' => $to->toDateTimeString()],
            $this->auditReason($request));

        return response()->json(['data' => $data]);
    }

    public function l2(int $mappingId, Request $request, InvestigationQuery $queries): JsonResponse
    {
        $this->requireMapping($mappingId);
        [$from, $to] = $this->window($request);
        $data = $queries->l2($mappingId, $from, $to);
        $this->audit('admin', $this->adminActorId(), 'view', 'investigation-l2', (string) $mappingId,
            ['window_start_utc' => $from->toDateTimeString(), 'window_end_utc' => $to->toDateTimeString()],
            $this->auditReason($request));

        return response()->json(['data' => $data]);
    }

    public function correlate(Request $request, SignalCorrelator $correlator): JsonResponse
    {
        $validated = $request->validate(['mapping_id' => ['required', 'integer', 'min:1']]);
        $this->requireMapping((int) $validated['mapping_id']);
        [$from, $to] = $this->window($request);

        $data = $correlator->correlate((int) $validated['mapping_id'], $from, $to);
        $this->audit('admin', $this->adminActorId(), 'view', 'signal-correlation', (string) $validated['mapping_id'],
            ['window_start_utc' => $from->toDateTimeString(), 'window_end_utc' => $to->toDateTimeString()],
            $this->auditReason($request));

        return response()->json([
            'data' => $data,
        ]);
    }

    public function issueFreeze(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'entry_mapping_id' => ['required', 'integer', 'min:1'],
            // F-P-06-21: cap the id list so a freeze command cannot carry
            // an unbounded array into the JSON column.
            'user_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'user_ids.*' => ['required', 'integer', 'min:1'],
            'window_start_utc' => ['required', 'string'],
            'window_end_utc' => ['required', 'string'],
            'reason' => ['required', 'string'],
            'event_ref' => ['required', 'string', 'max:128'],
        ]);
        if (trim($validated['reason']) === '') {
            throw ValidationException::withMessages(['reason' => 'reason is required.']);
        }
        $start = $this->assertUtcTimestamp($validated['window_start_utc'], 'window_start_utc');
        $end = $this->assertUtcTimestamp($validated['window_end_utc'], 'window_end_utc');
        if (!$end->gt($start)) {
            throw ValidationException::withMessages(['window_end_utc' => 'The end must be later than the start.']);
        }

        $mapping = DB::table('log3_entry_mappings')
            ->where('id', $validated['entry_mapping_id'])->where('status', 'active')->first();
        if (!$mapping) {
            abort(404, 'Entry mapping not found');
        }
        try {
            $aliases = json_decode($mapping->alias_set, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // F-P-06-22: corrupt stored JSON is a data problem on the
            // mapping, reported as a validation error, not a bare 500.
            throw ValidationException::withMessages(['entry_mapping_id' => 'Entry mapping alias data is corrupted.']);
        }
        $nodeIds = $aliases['node_ids'] ?? [];
        if (!is_array($nodeIds) || count($nodeIds) !== 1 || (int) $mapping->machine_id < 1) {
            throw ValidationException::withMessages(['entry_mapping_id' => 'Entry mapping must resolve to one machine and one node.']);
        }

        $issuedBy = $this->adminActorId();
        $commandId = DB::transaction(function () use ($validated, $mapping, $nodeIds, $issuedBy, $start, $end): int {
            $commandId = DB::table('log3_freeze_commands')->insertGetId([
                'event_ref' => trim($validated['event_ref']),
                'entry_mapping_id' => $mapping->id,
                'entry_mapping_version' => $mapping->mapping_version,
                'machine_id' => $mapping->machine_id,
                'node_id' => (int) $nodeIds[0],
                'user_ids' => json_encode(array_values(array_unique($validated['user_ids'])), JSON_THROW_ON_ERROR),
                'window_start_utc' => $start->toDateTimeString(),
                'window_end_utc' => $end->toDateTimeString(),
                'reason' => trim($validated['reason']),
                'issued_by' => $issuedBy,
                'status' => 'pending',
                'slice_id' => null,
                'ack_detail' => null,
                'created_at' => now('UTC')->toDateTimeString(),
                'updated_at' => now('UTC')->toDateTimeString(),
            ]);
            $this->audit('admin', $issuedBy, 'issue', 'freeze_command', (string) $commandId,
                ['entry_mapping_id' => (int) $mapping->id, 'node_id' => (int) $nodeIds[0]],
                trim($validated['reason']));
            return $commandId;
        });

        return response()->json(['data' => ['command_id' => $commandId, 'status' => 'pending']], 201);
    }

    public function viewSlice(Request $request, int $id): JsonResponse
    {
        $snapshot = DB::transaction(function () use ($id): array {
            $slice = DB::table('log3_evidence_slices')->where('id', $id)->whereNull('deleted_at')->first();
            if (!$slice || CarbonImmutable::parse($slice->expires_at, 'UTC')->lte(CarbonImmutable::now('UTC'))) {
                abort(404, 'Slice not found');
            }
            $rowTotal = DB::table('log3_evidence_rows')->where('slice_id', $id)->count();
            $rows = DB::table('log3_evidence_rows')->where('slice_id', $id)->orderBy('id')
                ->limit(self::SLICE_ROWS_LIMIT)->get();

            return ['slice' => $slice, 'rows' => $rows, 'row_total' => $rowTotal];
        });
        $reason = $this->accessReason($request);
        $actorId = $this->adminActorId();
        $this->audit('admin', $actorId, 'view', 'slice', (string) $id,
            ['row_count' => $snapshot['rows']->count(), 'machine_id' => (int) $snapshot['slice']->machine_id], $reason);

        return response()->json(['data' => [
            'slice' => $snapshot['slice'],
            'rows' => $snapshot['rows'],
            'row_total' => $snapshot['row_total'],
            'rows_truncated' => $snapshot['row_total'] > $snapshot['rows']->count(),
        ]]);
    }

    public function extendSlice(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'extension_hours' => ['required', 'integer', 'min:1', 'max:72'],
            'necessity_reason' => ['required', 'string'],
        ]);
        if (trim($validated['necessity_reason']) === '') {
            throw ValidationException::withMessages(['necessity_reason' => 'necessity_reason is required.']);
        }
        $actorId = $this->adminActorId();
        $target = DB::transaction(function () use ($id, $validated, $actorId): CarbonImmutable {
            $slice = DB::table('log3_evidence_slices')->where('id', $id)->lockForUpdate()->first();
            if (!$slice || $slice->deleted_at !== null
                || CarbonImmutable::parse($slice->expires_at, 'UTC')->lte(CarbonImmutable::now('UTC'))) {
                abort(404, 'Slice not found');
            }

            $received = CarbonImmutable::parse($slice->received_at, 'UTC');
            $target = $received->addHours((int) $validated['extension_hours']);
            if ($target->gt($received->addHours(72))) {
                throw ValidationException::withMessages(['extension_hours' => 'Total lifetime cannot exceed 72 hours.']);
            }
            if (!$target->gt(CarbonImmutable::parse($slice->expires_at, 'UTC'))) {
                throw ValidationException::withMessages(['extension_hours' => 'The new expiry must be later than the current expiry.']);
            }
            DB::table('log3_evidence_slices')->where('id', $id)->update([
                'expires_at' => $target->toDateTimeString(),
                'extended_reason' => trim($validated['necessity_reason']),
            ]);
            $this->audit('admin', $actorId, 'extend', 'slice', (string) $id,
                ['expires_at' => $target->format('Y-m-d\TH:i:s\Z')],
                trim($validated['necessity_reason']));

            return $target;
        });

        return response()->json(['data' => ['id' => $id, 'expires_at' => $target->format('Y-m-d\TH:i:s\Z')]]);
    }

    public function deleteSlice(Request $request, int $id): JsonResponse
    {
        $reason = $this->accessReason($request);
        $actorId = $this->adminActorId();
        DB::transaction(function () use ($id, $actorId, $reason) {
            $slice = DB::table('log3_evidence_slices')->where('id', $id)->lockForUpdate()->first();
            if (!$slice || $slice->deleted_at !== null) {
                abort(404, 'Slice not found');
            }
            DB::table('log3_evidence_rows')->where('slice_id', $id)->delete();
            DB::table('log3_evidence_slices')->where('id', $id)->update([
                'deleted_at' => now('UTC')->toDateTimeString(),
            ]);
            $this->audit('admin', $actorId, 'delete', 'slice', (string) $id,
                ['rows_deleted' => true], $reason);
        });

        return response()->json(['data' => ['id' => $id, 'deleted' => true]]);
    }

    private function auditReason(Request $request): string
    {
        $reason = $request->attributes->get('log3_access_reason');
        if (is_string($reason) && trim($reason) !== '') {
            return trim($reason);
        }

        return $this->accessReason($request);
    }

    private function adminActorId(): string
    {
        $actorId = auth()->id();
        abort_unless($actorId !== null, 401);

        return (string) $actorId;
    }

    private function accessReason(Request $request): string
    {
        $reason = \App\Support\Log3Reason::decodeFromHeader($request->header('X-Log3-Reason'));
        if ($reason === null || trim($reason) === '') {
            $reason = $request->query('reason');
        }
        if (!is_string($reason) || trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'X-Log3-Reason header or reason parameter is required.']);
        }
        return trim($reason);
    }

    private function audit(string $actorType, ?string $actorId, string $action, string $targetType,
        string $targetId, mixed $scope, ?string $reason): void
    {
        DB::table('log3_access_audit')->insert([
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'scope' => is_array($scope) ? json_encode($scope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : $scope,
            'reason' => $reason,
            'created_at' => now('UTC')->toDateTimeString(),
        ]);
    }

    private function requireMapping(int $mappingId): void
    {
        abort_unless(DB::table('log3_entry_mappings')->where('id', $mappingId)->exists(), 404);
    }

    private function window(Request $request): array
    {
        $validated = $request->validate([
            'window_start_utc' => ['required', 'string'],
            'window_end_utc' => ['required', 'string'],
        ]);
        $from = $this->assertUtcTimestamp($validated['window_start_utc'], 'window_start_utc');
        $to = $this->assertUtcTimestamp($validated['window_end_utc'], 'window_end_utc');
        if (!$to->gt($from)) {
            throw ValidationException::withMessages(['window_end_utc' => 'The end must be later than the start.']);
        }

        return [$from, $to];
    }

    private function assertUtcTimestamp(string $value, string $field): CarbonImmutable
    {
        if (!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/', $value)) {
            throw ValidationException::withMessages([$field => 'Timestamp must be UTC in YYYY-MM-DDTHH:MM:SSZ format.']);
        }
        $parsed = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $value, 'UTC');
        if (!$parsed || $parsed->format('Y-m-d\TH:i:s\Z') !== $value) {
            throw ValidationException::withMessages([$field => 'Timestamp is not a valid UTC time.']);
        }

        return $parsed;
    }
}
