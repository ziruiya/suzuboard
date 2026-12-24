<?php

namespace App\Services\Log3;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EntryMappingResolver
{
    public function register(array $data): object
    {
        $allowedKinds = config('log3.entry_kinds');
        $allowedGroups = config('log3.group_keys');
        if (!in_array($data['entry_kind'] ?? null, $allowedKinds, true)
            || !in_array($data['group_key'] ?? null, $allowedGroups, true)
            || !is_string($data['mapping_version'] ?? null)
            || trim($data['mapping_version']) === ''
            || strlen($data['mapping_version']) > 96
            || !is_array($data['alias_set'] ?? null)
            || !array_key_exists('node_ids', $data['alias_set'])
            || !is_array($data['alias_set']['node_ids'])
            || !$data['alias_set']['node_ids']) {
            throw ValidationException::withMessages(['mapping' => 'Invalid LOG-3 entry mapping.']);
        }

        foreach ($data['alias_set']['node_ids'] as $nodeId) {
            if (!is_int($nodeId) || $nodeId < 1) {
                throw ValidationException::withMessages(['mapping' => 'alias_set.node_ids must contain positive integers.']);
            }
        }
        $from = $this->time($data['effective_from'] ?? null, 'effective_from');
        $to = isset($data['effective_to']) && $data['effective_to'] !== ''
            ? $this->time($data['effective_to'], 'effective_to')
            : null;
        if ($to && !$to->gt($from)) {
            throw ValidationException::withMessages(['effective_to' => 'effective_to must be later than effective_from.']);
        }
        if (isset($data['machine_id']) && (!is_int($data['machine_id']) || $data['machine_id'] < 1)) {
            throw ValidationException::withMessages(['machine_id' => 'machine_id must be a positive integer or null.']);
        }

        // F-P-22-29: refuse a registration that overlaps an existing
        // active mapping on node set x effective period. resolve() would
        // otherwise deterministically answer multiple_mappings for every
        // shared node in the overlap and the whole segment's attribution
        // would turn AMBIGUOUS. The re-check runs in the same transaction
        // as the insert, with the active rows locked, so two concurrent
        // overlapping registrations cannot both pass.
        $newNodes = array_map('intval', $data['alias_set']['node_ids']);
        $id = DB::transaction(function () use ($data, $from, $to, $newNodes): int {
            $overlapping = DB::table('log3_entry_mappings')
                ->where('status', 'active')
                ->where('effective_from', '<', $to?->toDateTimeString() ?? '9999-12-31 23:59:59')
                ->where(fn ($query) => $query->whereNull('effective_to')
                    ->orWhere('effective_to', '>', $from->toDateTimeString()))
                ->lockForUpdate()->get(['id', 'alias_set']);
            foreach ($overlapping as $existing) {
                $decoded = json_decode((string) $existing->alias_set, true);
                $existingNodes = array_map('intval', $decoded['node_ids'] ?? (array_is_list($decoded ?? []) ? $decoded : []));
                if (array_intersect($newNodes, $existingNodes)) {
                    throw ValidationException::withMessages([
                        'mapping' => 'Mapping overlaps active mapping #' . $existing->id . ' on node set and effective period.',
                    ]);
                }
            }

            return DB::table('log3_entry_mappings')->insertGetId([
                'mapping_version' => trim($data['mapping_version']),
                'entry_kind' => $data['entry_kind'],
                'machine_id' => $data['machine_id'] ?? null,
                'group_key' => $data['group_key'],
                'alias_set' => json_encode($data['alias_set'], JSON_THROW_ON_ERROR),
                'effective_from' => $from->toDateTimeString(),
                'effective_to' => $to?->toDateTimeString(),
                'status' => 'active',
                'created_at' => now('UTC')->toDateTimeString(),
                'updated_at' => now('UTC')->toDateTimeString(),
            ]);
        });

        return DB::table('log3_entry_mappings')->where('id', $id)->first();
    }

    public function resolve(
        int $nodeId,
        string $windowStart,
        ?int $agentGeneration = null,
        ?int $subjectUserId = null,
        array $originalAssociationKey = [],
        bool $recordAmbiguous = true,
    ): array {
        $start = CarbonImmutable::parse($windowStart, 'UTC');
        $end = $start->addMinutes(5);
        $matches = DB::table('log3_entry_mappings')
            ->where(fn ($query) => $query->where('status', 'active')
                ->orWhere(fn ($retired) => $retired->where('status', 'retired')->whereNotNull('effective_to')))
            ->where('effective_from', '<=', $start->toDateTimeString())
            ->where(fn ($query) => $query->whereNull('effective_to')
                ->orWhere('effective_to', '>=', $end->toDateTimeString()))
            ->when(DB::getDriverName() === 'mysql', fn ($query) => $query->whereRaw(
                "JSON_VALID(alias_set) AND (JSON_CONTAINS(alias_set, CAST(? AS JSON), '$.node_ids') OR JSON_CONTAINS(alias_set, CAST(? AS JSON), '$'))",
                [(string) $nodeId, (string) $nodeId]))
            ->when(DB::getDriverName() === 'sqlite', fn ($query) => $query->whereRaw(
                "json_valid(alias_set) AND (EXISTS (SELECT 1 FROM json_each(alias_set, '$.node_ids') WHERE value = ?) OR EXISTS (SELECT 1 FROM json_each(alias_set) WHERE value = ?))",
                [$nodeId, $nodeId]))
            ->orderBy('id')->get();
        $matches = $matches->filter(fn (object $mapping): bool => $this->includesNode($mapping->alias_set, $nodeId))
            ->values();

        if ($matches->count() === 1) {
            return ['mapping' => $matches->first(), 'reason' => null, 'candidate_mapping_ids' => [(int) $matches[0]->id]];
        }

        $reason = $matches->isEmpty() ? 'no_mapping' : 'multiple_mappings';
        $candidates = $matches->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($recordAmbiguous) {
            $this->recordAmbiguous(
                $nodeId,
                $windowStart,
                $reason,
                $agentGeneration,
                $subjectUserId,
                $originalAssociationKey + ['candidate_mapping_ids' => $candidates],
            );
        }

        return ['mapping' => null, 'reason' => $reason, 'candidate_mapping_ids' => $candidates];
    }

    public function recordAmbiguous(
        int $nodeId,
        string $windowStart,
        string $reason,
        ?int $agentGeneration,
        ?int $subjectUserId,
        array $originalAssociationKey,
    ): void {
        $association = [
            'node_id' => $nodeId,
            'agent_generation' => $agentGeneration,
            'window_start_utc' => $windowStart,
            'subject_user_id' => $subjectUserId,
            'reason' => $reason,
            'original_association_key' => $originalAssociationKey,
        ];
        $key = hash('sha256', json_encode($association, JSON_THROW_ON_ERROR));
        // created_at records the FIRST observation of this ambiguity; a
        // repeat observation updates the mutable fields only.
        $values = [
            'node_id' => $nodeId,
            'agent_generation' => $agentGeneration,
            'subject_user_id' => $subjectUserId,
            'entry_identifier' => (string) $nodeId,
            'window_start_utc' => CarbonImmutable::parse($windowStart, 'UTC')->toDateTimeString(),
            'reason' => $reason,
            'original_association_key' => json_encode($originalAssociationKey, JSON_THROW_ON_ERROR),
        ];
        if (DB::table('log3_ambiguous_entries')->where('observation_key', $key)->exists()) {
            DB::table('log3_ambiguous_entries')->where('observation_key', $key)->update($values);
        } else {
            DB::table('log3_ambiguous_entries')->insert($values + [
                'observation_key' => $key,
                'created_at' => now('UTC')->toDateTimeString(),
            ]);
        }
    }

    public function retire(int $mappingId): bool
    {
        $mapping = DB::table('log3_entry_mappings')->where('id', $mappingId)->where('status', 'active')->first();
        if (!$mapping) {
            return false;
        }
        $effectiveTo = now('UTC');
        if ($mapping->effective_to !== null) {
            $existingEnd = CarbonImmutable::parse($mapping->effective_to, 'UTC');
            if ($existingEnd->lt($effectiveTo)) {
                $effectiveTo = $existingEnd;
            }
        }

        return DB::table('log3_entry_mappings')->where('id', $mappingId)->where('status', 'active')->update([
            'status' => 'retired',
            'effective_to' => $effectiveTo->toDateTimeString(),
            'updated_at' => now('UTC')->toDateTimeString(),
        ]) === 1;
    }

    private function includesNode(string $aliases, int $nodeId): bool
    {
        try {
            $decoded = json_decode($aliases, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false; // one corrupt alias_set row must not break every resolve()
        }
        if (!is_array($decoded)) {
            return false;
        }
        $nodeIds = $decoded['node_ids'] ?? (array_is_list($decoded) ? $decoded : []);
        if (!is_array($nodeIds)) {
            return false;
        }

        return in_array($nodeId, $nodeIds, true) || in_array((string) $nodeId, $nodeIds, true);
    }

    private function time(mixed $value, string $field): CarbonImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            throw ValidationException::withMessages([$field => "$field is required."]);
        }

        // Strict formats only (ISO-Z or 'Y-m-d H:i:s', round-trip checked);
        // relative strings such as 'tomorrow' are not UTC timestamps.
        foreach (['Y-m-d\TH:i:s\Z', 'Y-m-d H:i:s'] as $format) {
            try {
                $parsed = CarbonImmutable::createFromFormat($format, $value, 'UTC');
            } catch (\Throwable) {
                continue;
            }
            if ($parsed && $parsed->format($format) === $value) {
                return $parsed;
            }
        }

        throw ValidationException::withMessages([$field => "$field must be a valid UTC timestamp."]);
    }
}
