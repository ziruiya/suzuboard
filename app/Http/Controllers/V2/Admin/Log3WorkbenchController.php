<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\Log3\InvestigationQuery;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class Log3WorkbenchController extends Controller
{
    public function l1(int $mappingId, Request $request, InvestigationQuery $queries): JsonResponse
    {
        [$from, $to] = $this->window($request);
        abort_unless(DB::table('log3_entry_mappings')->where('id', $mappingId)->exists(), 404);
        $data = $queries->l1($mappingId, $from, $to);
        $this->audit('view', 'investigation-l1', (string) $mappingId, [
            'mapping_id' => $mappingId,
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
        ], $request);

        return response()->json(['data' => $data]);
    }

    public function l2(int $mappingId, Request $request, InvestigationQuery $queries): JsonResponse
    {
        [$from, $to] = $this->window($request);
        abort_unless(DB::table('log3_entry_mappings')->where('id', $mappingId)->exists(), 404);
        $data = $queries->l2($mappingId, $from, $to);
        $this->audit('view', 'investigation-l2', (string) $mappingId, [
            'mapping_id' => $mappingId,
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
        ], $request);

        return response()->json(['data' => $data]);
    }

    public function l3(Request $request, int $eventId): JsonResponse
    {
        $data = DB::transaction(function () use ($request, $eventId): array {
            $event = DB::table('log3_signal_events')->where('id', $eventId)->first();
            abort_unless($event !== null, 404);
            $case = DB::table('log3_investigation_cases')->where('event_id', $eventId)->first();
            $eventStart = CarbonImmutable::parse((string) $event->window_start_utc, 'UTC');
            // LOG-3 signal events are correlated on authoritative five-minute windows.
            $eventEnd = $eventStart->addMinutes(5);

            $boundCandidates = DB::table('log3_freeze_commands as c')
                ->join('log3_evidence_slices as s', 's.command_id', '=', 'c.id')
                ->select('c.id as command_id', 'c.user_ids', 's.*')
                ->where('c.event_ref', 'event-' . $eventId)
                ->where('c.entry_mapping_id', $event->entry_mapping_id)
                ->where('c.entry_mapping_version', $event->mapping_version)
                ->where('s.entry_mapping_id', $event->entry_mapping_id)
                ->where('s.entry_mapping_version', $event->mapping_version)
                ->where('s.window_start_utc', '<', $eventEnd->toDateTimeString())
                ->where('s.window_end_utc', '>', $eventStart->toDateTimeString())
                ->orderByDesc('s.received_at')
                ->get();
            $bound = $boundCandidates->first(function (object $candidate) use ($event): bool {
                if ($event->subject_user_id === null) {
                    return true;
                }

                $userIds = json_decode((string) $candidate->user_ids, true);
                return is_array($userIds)
                    && in_array((int) $event->subject_user_id, $userIds, true);
            });

            if (!$bound || $bound->deleted_at !== null
                || CarbonImmutable::parse((string) $bound->expires_at, 'UTC')->lte(CarbonImmutable::now('UTC'))) {
                $data = [
                    'event' => $this->eventShape($event),
                    'authorized_scope' => null,
                    'slice_available' => false,
                    'evidence_present' => false,
                    'facts_by_source' => [],
                    'evidence_quality' => 'LOW',
                    'reason' => 'no_live_slice_bound_to_this_event',
                    'coverage' => [
                        'agent_ring_coverage' => 'not_reported',
                        'panel_copy_expires_at' => null,
                        'panel_copy_lifetime_hours' => null,
                        'panel_copy_remaining_hours' => null,
                    ],
                    'coverage_gaps' => ['no_live_slice_bound_to_this_event'],
                    'overflow_rows' => [],
                    'omitted_count' => 0,
                ];
            } else {
                $rows = DB::table('log3_evidence_rows')->where('slice_id', $bound->id)->orderBy('id')->get();
                if ($case && $case->rule_set_snapshot !== null) {
                    $rules = json_decode((string) $case->rule_set_snapshot, false, 32, JSON_THROW_ON_ERROR);
                } else {
                    $rules = DB::table('log3_category_rule_versions')->where('active', true)->get();
                }
                $grouped = [];
                $overflow = [];
                $omitted = 0;
                $quality = $rows->isEmpty() ? 'NONE' : 'HIGH';
                foreach ($rows as $row) {
                    $category = $this->resolveCategory($row, $rules);
                    $shape = (array) $row;
                    $shape['resolved_category'] = $category;
                    $grouped[(string) $row->fact_source][] = $shape;
                    if ((bool) $row->overflow) {
                        $overflow[] = $shape;
                    }
                    $omitted += (int) $row->omitted_count;
                    $rowQuality = (int) $row->evidence_quality >= 1 ? 'HIGH' : 'LOW';
                    $rank = ['LOW' => 1, 'MED' => 2, 'HIGH' => 3];
                    if ($rank[$rowQuality] < $rank[$quality]) {
                        $quality = $rowQuality;
                    }
                }
                $data = [
                    'event' => $this->eventShape($event),
                    'authorized_scope' => [
                        'entry_mapping_id' => (int) $bound->entry_mapping_id,
                        'entry_mapping_version' => $bound->entry_mapping_version,
                        'node_id' => (int) $bound->node_id,
                        'agent_generation' => (int) $bound->agent_generation,
                        'user_ids' => json_decode((string) $bound->user_ids, true, 16, JSON_THROW_ON_ERROR),
                        'window_start_utc' => $bound->window_start_utc,
                        'window_end_utc' => $bound->window_end_utc,
                        'freeze_reason' => $bound->freeze_reason,
                    ],
                    'slice_available' => true,
                    'evidence_present' => $rows->isNotEmpty(),
                    'slice_id' => (int) $bound->id,
                    'facts_by_source' => $grouped,
                    'evidence_quality' => $quality,
                    'coverage' => $this->coverageHours($bound),
                    'coverage_gaps' => [],
                    'overflow_rows' => $overflow,
                    'omitted_count' => $omitted,
                ];
            }

            $this->audit('view', 'investigation-l3', (string) $eventId,
                ['event_id' => $eventId, 'slice_id' => $data['slice_id'] ?? null], $request);

            return $data;
        });

        return response()->json(['data' => $data]);
    }

    public function freezeStatus(Request $request): JsonResponse
    {
        $commands = DB::table('log3_freeze_commands as c')
            ->leftJoin('log3_evidence_slices as s', 's.command_id', '=', 'c.id')
            ->select('c.*', 's.id as evidence_slice_id', 's.expires_at', 's.received_at', 's.deleted_at')
            ->orderByDesc('c.id')->limit(100)->get()
            ->map(function (object $command): array {
                $storedSliceId = $command->slice_id;
                $sliceIsLive = $storedSliceId !== null
                    && $command->evidence_slice_id !== null
                    && (int) $command->evidence_slice_id === (int) $storedSliceId
                    && $command->deleted_at === null
                    && CarbonImmutable::parse((string) $command->expires_at, 'UTC')->gt(CarbonImmutable::now('UTC'));
                $status = match ($command->status) {
                    'pending' => 'issued',
                    'failed' => 'failed',
                    'uploaded' => $storedSliceId === null
                        ? 'uploaded'
                        : ($sliceIsLive ? 'evidence_available' : 'uploaded_expired'),
                    'expired' => 'expired',
                    default => $command->status,
                };
                return [
                    'command_id' => (int) $command->id,
                    'event_ref' => $command->event_ref,
                    'status' => $status,
                    'pinned' => false,
                    'uploaded' => $command->status === 'uploaded',
                    'acknowledged' => $command->status === 'uploaded' && $storedSliceId !== null,
                    'expired' => $status === 'uploaded_expired' || $status === 'expired',
                    'slice_id' => $storedSliceId !== null ? (int) $storedSliceId : null,
                    'expires_at' => $command->expires_at,
                ];
            });
        $this->audit('view', 'freeze-status', '*', ['count' => $commands->count()], $request);

        return response()->json(['data' => $commands]);
    }

    public function listCases(Request $request): JsonResponse
    {
        // F-P-06-24: bound the result set like freezeStatus/auditQuery do.
        $cases = DB::table('log3_investigation_cases')->orderByDesc('id')->limit(200)->get();
        $this->audit('view', 'investigation-cases', '*', ['count' => $cases->count()], $request);

        return response()->json(['data' => $cases]);
    }

    public function openCase(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'event_id' => ['required', 'integer', 'min:1'],
        ]);
        $eventId = (int) $validated['event_id'];
        $reason = $request->attributes->get('log3_access_reason');
        [$id, $created] = DB::transaction(function () use ($eventId, $reason): array {
            $event = DB::table('log3_signal_events')->where('id', $eventId)->lockForUpdate()->first();
            abort_unless($event !== null, 404);
            $existing = DB::table('log3_investigation_cases')->where('event_id', $event->id)->lockForUpdate()->first();
            if ($existing) {
                $id = (int) $existing->id;
                $created = false;
            } else {
                try {
                    $id = DB::table('log3_investigation_cases')->insertGetId([
                        'event_id' => $event->id,
                        'event_key' => $event->event_key,
                        'entry_mapping_id' => $event->entry_mapping_id,
                        'mapping_version' => $event->mapping_version,
                        'subject_user_id' => $event->subject_user_id,
                        'window_start_utc' => $event->window_start_utc,
                        'state' => 'open',
                        'conclusion' => null,
                        'external_evidence_ref' => null,
                        'rule_version_id' => null,
                        'rule_version' => null,
                        'rule_set_snapshot' => null,
                        'reason' => $reason,
                        'opened_by' => (string) auth()->id(),
                        'closed_reason' => null,
                        'created_at' => now('UTC')->toDateTimeString(),
                        'updated_at' => now('UTC')->toDateTimeString(),
                    ]);
                    $created = true;
                } catch (\Illuminate\Database\UniqueConstraintViolationException $exception) {
                    $existing = DB::table('log3_investigation_cases')->where('event_id', $event->id)->first();
                    if (!$existing) {
                        throw $exception;
                    }

                    $id = (int) $existing->id;
                    $created = false;
                }
            }

            $this->audit('adjudicate', 'investigation-case', (string) $id,
                ['event_id' => (int) $event->id, 'state' => 'open'], $reason);
            return [(int) $id, $created];
        });

        return response()->json(['data' => DB::table('log3_investigation_cases')->where('id', $id)->first()], $created ? 201 : 200);
    }

    public function transitionCase(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'state' => ['required', Rule::in(['evidence-gathering', 'adjudication', 'closed'])],
            'closed_reason' => ['nullable', 'string'],
        ]);
        $target = (string) $validated['state'];
        $case = DB::transaction(function () use ($request, $id, $target, $validated): object {
            $case = DB::table('log3_investigation_cases')->where('id', $id)->lockForUpdate()->first();
            abort_unless($case !== null, 404);
            if ($case->state === 'closed') {
                throw ValidationException::withMessages(['state' => 'Closed cases are immutable.']);
            }
            $allowed = match ($case->state) {
                'open' => ['evidence-gathering'],
                'evidence-gathering' => ['adjudication'],
                'adjudication' => ['closed'],
                default => [],
            };
            if (!in_array($target, $allowed, true)) {
                throw ValidationException::withMessages(['state' => 'Invalid case state transition.']);
            }
            if ($target === 'closed' && $case->conclusion === null) {
                throw ValidationException::withMessages(['state' => 'A conclusion is required before closing.']);
            }
            $updates = ['state' => $target, 'updated_at' => now('UTC')->toDateTimeString()];
            if ($target === 'closed') {
                // F-P-06-26: a case may not close without a recorded
                // reason (mirrors the confirmed_cause evidence guard).
                $closedReason = trim((string) ($validated['closed_reason'] ?? ''));
                if ($closedReason === '') {
                    throw ValidationException::withMessages(['closed_reason' => 'A closed reason is required when closing a case.']);
                }
                $updates['closed_reason'] = $closedReason;
            }
            DB::table('log3_investigation_cases')->where('id', $id)->update($updates);
            $this->audit('adjudicate', 'investigation-case', (string) $id,
                ['from' => $case->state, 'to' => $target], $request);

            return DB::table('log3_investigation_cases')->where('id', $id)->first();
        });

        return response()->json(['data' => $case]);
    }

    public function adjudicate(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'conclusion' => ['required', Rule::in([
                'temporal_correlation',
                'behavioral_anomaly',
                'external_block_evidence',
                'confirmed_cause',
            ])],
            'external_evidence_ref' => ['nullable', 'string', 'max:255'],
        ]);
        $conclusion = (string) $validated['conclusion'];
        $externalRef = trim((string) ($validated['external_evidence_ref'] ?? ''));
        if ($conclusion === 'confirmed_cause' && $externalRef === '') {
            throw ValidationException::withMessages([
                'external_evidence_ref' => 'confirmed_cause requires a non-empty external evidence reference.',
            ]);
        }
        $case = DB::transaction(function () use ($request, $id, $conclusion, $externalRef): object {
            $case = DB::table('log3_investigation_cases')->where('id', $id)->lockForUpdate()->first();
            abort_unless($case !== null, 404);
            if ($case->state === 'closed') {
                throw ValidationException::withMessages(['state' => 'Closed cases are immutable.']);
            }
            if ($case->state !== 'adjudication') {
                throw ValidationException::withMessages(['state' => 'Case must be in adjudication state.']);
            }
            if ($case->subject_user_id !== null) {
                $distinctKinds = DB::table('log3_signal_events')
                    ->where('entry_mapping_id', $case->entry_mapping_id)
                    ->where('mapping_version', $case->mapping_version)
                    ->where('window_start_utc', $case->window_start_utc)
                    ->where('subject_user_id', $case->subject_user_id)
                    ->distinct()->count('signal_kind');
                if ($distinctKinds <= 1) {
                    throw ValidationException::withMessages([
                        'conclusion' => 'A user-level conclusion may not rest on exactly one signal kind.',
                    ]);
                }
            }

            $activeRules = DB::table('log3_category_rule_versions')
                ->where('active', true)
                ->orderBy('id')
                ->get(['id', 'name', 'rule_version', 'match_type', 'match_value']);
            $snapshot = $activeRules->map(static fn (object $rule): array => [
                'id' => (int) $rule->id,
                'name' => (string) $rule->name,
                'rule_version' => (int) $rule->rule_version,
                'match_type' => (string) $rule->match_type,
                'match_value' => (string) $rule->match_value,
            ])->all();
            // F-P-06-25: the single rule_version label is only truthful
            // when every active rule shares one name. With several rule
            // names the complete set already lives in rule_set_snapshot,
            // so leave the label unset instead of attributing the case
            // to whichever unrelated rule was created last.
            $ruleVersion = $activeRules->pluck('name')->unique()->count() === 1
                ? $activeRules->sortByDesc('id')->first()
                : null;
            DB::table('log3_investigation_cases')->where('id', $id)->update([
                'conclusion' => $conclusion,
                'external_evidence_ref' => $externalRef !== '' ? $externalRef : null,
                'rule_version_id' => $ruleVersion ? (int) $ruleVersion->id : null,
                'rule_version' => $ruleVersion ? $ruleVersion->name . '@' . $ruleVersion->rule_version : null,
                'rule_set_snapshot' => json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'updated_at' => now('UTC')->toDateTimeString(),
            ]);
            $this->audit('adjudicate', 'investigation-case', (string) $id, [
                'conclusion' => $conclusion,
                'external_evidence_ref' => $externalRef !== '' ? $externalRef : null,
                'rule_version_id' => $ruleVersion ? (int) $ruleVersion->id : null,
            ], $request);

            return DB::table('log3_investigation_cases')->where('id', $id)->first();
        });

        return response()->json(['data' => $case]);
    }

    public function listRules(Request $request): JsonResponse
    {
        // F-P-06-24: bound the result set like freezeStatus/auditQuery do.
        $rules = DB::table('log3_category_rule_versions')->orderBy('name')->orderByDesc('rule_version')->limit(200)->get();
        $this->audit('view', 'category-rules', '*', ['count' => $rules->count()], $request);

        return response()->json(['data' => $rules]);
    }

    public function createRule(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:128'],
            'match_type' => ['required', Rule::in(['domain_suffix', 'ip_cidr', 'port'])],
            'match_value' => ['required', 'string', 'max:255'],
            'basis' => ['required', 'string'],
            'false_positive_notes' => ['nullable', 'string'],
        ]);
        $name = trim($validated['name']);
        $matchValue = $this->validateRuleMatch($validated['match_type'], $validated['match_value']);
        $id = DB::transaction(function () use ($request, $validated, $name, $matchValue): int {
            $versions = DB::table('log3_category_rule_versions')
                ->where('name', $name)->orderBy('rule_version')->lockForUpdate()->get();
            $version = ((int) $versions->max('rule_version')) + 1;
            DB::table('log3_category_rule_versions')->where('name', $name)->update(['active' => false]);
            $id = DB::table('log3_category_rule_versions')->insertGetId([
                'name' => $name,
                'match_type' => $validated['match_type'],
                'match_value' => $matchValue,
                'rule_version' => $version,
                'basis' => trim($validated['basis']),
                'false_positive_notes' => isset($validated['false_positive_notes']) ? trim($validated['false_positive_notes']) : null,
                'active' => true,
                'created_at' => now('UTC')->toDateTimeString(),
                'updated_at' => now('UTC')->toDateTimeString(),
            ]);
            $this->audit('rule-write', 'category-rule', (string) $id,
                ['name' => $name, 'rule_version' => $version], $request);

            return (int) $id;
        });

        return response()->json(['data' => DB::table('log3_category_rule_versions')->where('id', $id)->first()], 201);
    }

    public function updateRule(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'match_type' => ['required', Rule::in(['domain_suffix', 'ip_cidr', 'port'])],
            'match_value' => ['required', 'string', 'max:255'],
            'basis' => ['required', 'string'],
            'false_positive_notes' => ['nullable', 'string'],
        ]);
        $matchValue = $this->validateRuleMatch($validated['match_type'], $validated['match_value']);
        $newId = DB::transaction(function () use ($request, $validated, $id, $matchValue): int {
            $old = DB::table('log3_category_rule_versions')->where('id', $id)->lockForUpdate()->first();
            abort_unless($old !== null, 404);
            $versions = DB::table('log3_category_rule_versions')
                ->where('name', $old->name)->orderBy('rule_version')->lockForUpdate()->get();
            $version = ((int) $versions->max('rule_version')) + 1;
            DB::table('log3_category_rule_versions')->where('name', $old->name)->update(['active' => false]);
            $newId = DB::table('log3_category_rule_versions')->insertGetId([
                'name' => $old->name,
                'match_type' => $validated['match_type'],
                'match_value' => $matchValue,
                'rule_version' => $version,
                'basis' => trim($validated['basis']),
                'false_positive_notes' => isset($validated['false_positive_notes']) ? trim($validated['false_positive_notes']) : null,
                'active' => true,
                'created_at' => now('UTC')->toDateTimeString(),
                'updated_at' => now('UTC')->toDateTimeString(),
            ]);
            $this->audit('rule-write', 'category-rule', (string) $newId,
                ['name' => $old->name, 'old_version' => (int) $old->rule_version, 'new_version' => $version], $request);

            return (int) $newId;
        });

        return response()->json(['data' => DB::table('log3_category_rule_versions')->where('id', $newId)->first()], 201);
    }

    public function auditQuery(Request $request): JsonResponse
    {
        $query = DB::table('log3_access_audit');
        $validated = $request->validate([
            'actor' => ['nullable', 'string', 'max:96'],
            'event' => ['nullable', 'string', 'max:96'],
            'from' => ['nullable', 'string'],
            'to' => ['nullable', 'string'],
        ]);
        $from = null;
        $to = null;
        if (!empty($validated['actor'])) {
            $query->where('actor_id', $validated['actor']);
        }
        if (!empty($validated['event'])) {
            // F-P-06-23: escape LIKE wildcards so %/_ in the filter cannot
            // widen the match to the whole audit table. The escape
            // character is declared explicitly (ESCAPE '!') so the
            // pattern means the same on MySQL and SQLite.
            $eventPattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $validated['event']) . '%';
            $query->where(function ($q) use ($eventPattern) {
                $q->whereRaw("target_id LIKE ? ESCAPE '!'", [$eventPattern])
                    ->orWhereRaw("scope LIKE ? ESCAPE '!'", [$eventPattern]);
            });
        }
        if (!empty($validated['from'])) {
            $from = $this->assertUtcTimestamp($validated['from'], 'from');
            $query->where('created_at', '>=', $from->toDateTimeString());
        }
        if (!empty($validated['to'])) {
            $to = $this->assertUtcTimestamp($validated['to'], 'to');
            $query->where('created_at', '<=', $to->toDateTimeString());
        }
        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get();
        $this->audit('audit-read', 'log3-access-audit', '*',
            [
                'actor' => $validated['actor'] ?? null,
                'event' => $validated['event'] ?? null,
                'from' => $from?->toIso8601String(),
                'to' => $to?->toIso8601String(),
            ], $request);

        return response()->json(['data' => $rows]);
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

    private function eventShape(object $event): array
    {
        return [
            'id' => (int) $event->id,
            'event_key' => $event->event_key,
            'entry_mapping_id' => (int) $event->entry_mapping_id,
            'mapping_version' => $event->mapping_version,
            'window_start_utc' => $event->window_start_utc,
            'signal_kind' => $event->signal_kind,
            'subject_user_id' => $event->subject_user_id === null ? null : (int) $event->subject_user_id,
            // F-P-06-28: one event with corrupt stored metrics must not
            // 500 the whole l3 response; degrade that field instead.
            'metrics' => $this->decodeMetrics($event->metrics),
            'evidence_quality' => $event->evidence_quality,
        ];
    }

    private function decodeMetrics(mixed $metrics): mixed
    {
        try {
            return json_decode((string) $metrics, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    private function coverageHours(object $slice): array
    {
        $received = CarbonImmutable::parse((string) $slice->received_at, 'UTC');
        $expires = CarbonImmutable::parse((string) $slice->expires_at, 'UTC');
        $now = CarbonImmutable::now('UTC');
        $remaining = max(0, $now->diffInHours($expires, false));
        return [
            'agent_ring_coverage' => 'not_reported',
            'panel_copy_expires_at' => $expires->toIso8601String(),
            'panel_copy_lifetime_hours' => $received->diffInHours($expires, false),
            'panel_copy_remaining_hours' => $remaining,
        ];
    }

    private function validateRuleMatch(string $type, string $value): string
    {
        $value = trim($value);
        $valid = match ($type) {
            'domain_suffix' => $this->validDomainSuffix(ltrim($value, '.')),
            'ip_cidr' => $this->validCidr($value),
            'port' => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) !== false,
            default => false,
        };
        if (!$valid) {
            throw ValidationException::withMessages(['match_value' => 'Invalid match value for the selected shape.']);
        }

        return $type === 'domain_suffix' ? ltrim($value, '.') : $value;
    }

    private function validDomainSuffix(string $suffix): bool
    {
        if ($suffix === '' || $suffix === '.' || $suffix === '..') {
            return false;
        }
        $labels = explode('.', $suffix);
        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63
                || preg_match('/\A[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?\z/', $label) !== 1) {
                return false;
            }
        }

        return true;
    }

    private function validCidr(string $cidr): bool
    {
        if (substr_count($cidr, '/') !== 1) {
            return false;
        }
        [$address, $prefix] = explode('/', $cidr, 2);
        $packedAddress = @inet_pton($address);
        if ($packedAddress === false || preg_match('/\A[0-9]+\z/', $prefix) !== 1) {
            return false;
        }

        return (int) $prefix <= strlen($packedAddress) * 8;
    }

    private function resolveCategory(object $row, mixed $rules): string
    {
        $orderedRules = collect($rules)->all();
        $typeSpecificity = ['domain_suffix' => 0, 'ip_cidr' => 1, 'port' => 2];
        usort($orderedRules, static function (object $left, object $right) use ($typeSpecificity): int {
            $typeOrder = ($typeSpecificity[$left->match_type] ?? PHP_INT_MAX)
                <=> ($typeSpecificity[$right->match_type] ?? PHP_INT_MAX);
            if ($typeOrder !== 0) {
                return $typeOrder;
            }

            // Precedence is domain suffix, then CIDR, then port; within a type the
            // most specific value wins, with the lowest persistent rule id as tie-breaker.
            $leftSpecificity = $left->match_type === 'ip_cidr'
                ? (int) (explode('/', (string) $left->match_value, 2)[1] ?? -1)
                : strlen((string) $left->match_value);
            $rightSpecificity = $right->match_type === 'ip_cidr'
                ? (int) (explode('/', (string) $right->match_value, 2)[1] ?? -1)
                : strlen((string) $right->match_value);

            return $rightSpecificity <=> $leftSpecificity ?: ((int) $left->id <=> (int) $right->id);
        });
        foreach ($orderedRules as $rule) {
            $value = trim((string) $rule->match_value);
            $matched = match ($rule->match_type) {
                'domain_suffix' => $row->dest_domain !== null && $this->domainMatchesSuffix(
                    (string) $row->dest_domain,
                    $value,
                ),
                'port' => (int) $row->dest_port === (int) $value,
                'ip_cidr' => $row->dest_ip !== null && $this->ipInCidr((string) $row->dest_ip, $value),
                default => false,
            };
            if ($matched) {
                return $rule->name;
            }
        }
        return trim((string) $row->category) !== '' ? (string) $row->category : 'uncategorized';
    }

    private function domainMatchesSuffix(string $domain, string $suffix): bool
    {
        $domain = strtolower($domain);
        $suffix = strtolower(ltrim($suffix, '.'));

        return $domain === $suffix || str_ends_with($domain, '.' . $suffix);
    }

    private function ipInCidr(string $ip, string $cidr): bool
    {
        if (substr_count($cidr, '/') !== 1) {
            return false;
        }
        [$subnet, $bits] = explode('/', $cidr, 2);
        if (preg_match('/\A[0-9]+\z/', $bits) !== 1) {
            return false;
        }
        $ipBinary = @inet_pton(trim($ip));
        $subnetBinary = @inet_pton(trim($subnet));
        if ($ipBinary === false || $subnetBinary === false || strlen($ipBinary) !== strlen($subnetBinary)) {
            return false;
        }
        $prefix = (int) $bits;
        if ($prefix < 0 || $prefix > strlen($ipBinary) * 8) {
            return false;
        }
        $fullBytes = intdiv($prefix, 8);
        $remaining = $prefix % 8;
        if (substr($ipBinary, 0, $fullBytes) !== substr($subnetBinary, 0, $fullBytes)) {
            return false;
        }
        if ($remaining === 0) {
            return true;
        }
        $mask = (0xff << (8 - $remaining)) & 0xff;
        return ((ord($ipBinary[$fullBytes]) & $mask) === (ord($subnetBinary[$fullBytes]) & $mask));
    }

    private function audit(string $action, string $targetType, string $targetId, mixed $scope, string|Request $reasonSource): void
    {
        // F-P-06-27: never write an ownerless or reasonless audit row;
        // mirror the Investigation controller's adminActorId() guard.
        $actorId = auth()->id();
        if ($actorId === null || (string) $actorId === '') {
            abort(401);
        }
        $reason = $reasonSource instanceof Request
            ? (string) $reasonSource->attributes->get('log3_access_reason')
            : $reasonSource;
        if (trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => 'An audit reason is required.']);
        }
        DB::table('log3_access_audit')->insert([
            'actor_type' => 'admin',
            'actor_id' => (string) $actorId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'scope' => is_array($scope) ? json_encode($scope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : $scope,
            'reason' => $reason,
            'created_at' => now('UTC')->toDateTimeString(),
        ]);
    }
}
