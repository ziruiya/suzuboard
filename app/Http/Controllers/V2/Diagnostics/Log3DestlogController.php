<?php

namespace App\Http\Controllers\V2\Diagnostics;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\Log3\DestlogHash;
use App\Services\ServerService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class Log3DestlogController extends Controller
{
    public function commands(Request $request): JsonResponse
    {
        $machine = $request->attributes->get('machine_info');
        $commands = DB::table('log3_freeze_commands')
            ->where('machine_id', $machine->id)
            ->where('status', 'pending')
            ->orderBy('id')
            ->get()
            ->map(fn (object $command) => [
                'command_id' => (int) $command->id,
                'node_id' => (int) $command->node_id,
                'event_ref' => $command->event_ref,
                'entry_mapping_id' => (int) $command->entry_mapping_id,
                'user_ids' => $this->decodeUserIds($command->user_ids),
                'window_start_utc' => $this->utc($command->window_start_utc),
                'window_end_utc' => $this->utc($command->window_end_utc),
                'reason' => $command->reason,
                'issued_by' => $command->issued_by,
                'issued_at' => $this->utc($command->created_at),
            ])
            ->all();

        return response()->json(['commands' => $commands]);
    }

    public function ingest(Request $request): JsonResponse
    {
        $machine = $request->attributes->get('machine_info');
        $body = $request->validate([
            'command_id' => ['required', 'integer'],
            'machine_id' => ['required', 'integer'],
            'node_id' => ['required', 'integer', 'min:1'],
            'agent_generation' => ['required', 'integer'],
            'entry_mapping_id' => ['required', 'integer', 'min:1'],
            'window_start_utc' => ['required', 'string'],
            'window_end_utc' => ['required', 'string'],
            'row_count' => ['required', 'integer', 'min:0'],
            'sha256' => ['required', 'string', 'size:64'],
        ]);
        $rawBody = json_decode($request->getContent(), true);
        $rawRows = is_array($rawBody) && array_key_exists('rows', $rawBody)
            ? $rawBody['rows']
            : $request->input('rows');
        $count = is_array($rawRows) ? count($rawRows) : 0;
        if ($count > 20000) {
            return response()->json([
                'slice_id' => null,
                'received_rows' => $count,
                'hash_ok' => false,
                'existing_slice' => false,
            ]);
        }
        $topLevelIntegerColumns = [
            'command_id' => 'unsigned_bigint',
            'machine_id' => 'unsigned_bigint',
            'node_id' => 'int',
            'agent_generation' => 'int',
            'entry_mapping_id' => 'unsigned_bigint',
            'row_count' => 'unsigned_int',
        ];
        foreach ($topLevelIntegerColumns as $field => $columnType) {
            if (!$this->fitsDatabaseIntegerColumn($body[$field], $columnType)
                || ($field === 'agent_generation' && (int) $body[$field] < 0)) {
                return response()->json([
                    'slice_id' => null,
                    'received_rows' => $count,
                    'hash_ok' => false,
                    'existing_slice' => false,
                ]);
            }
        }
        $rows = $this->validatedRows($rawRows);
        if ($rows === null || (int) $body['row_count'] !== $count) {
            return response()->json([
                'slice_id' => null,
                'received_rows' => $count,
                'hash_ok' => false,
                'existing_slice' => false,
            ]);
        }
        $payloadStart = $this->strictUtcTimestamp($body['window_start_utc']);
        $payloadEnd = $this->strictUtcTimestamp($body['window_end_utc']);
        if (!$payloadStart || !$payloadEnd) {
            return response()->json([
                'slice_id' => null,
                'received_rows' => $count,
                'hash_ok' => false,
                'existing_slice' => false,
            ]);
        }

        $received = CarbonImmutable::now('UTC');
        $result = DB::transaction(function () use ($body, $rows, $machine, $received, $count, $payloadStart, $payloadEnd): array {
            $command = DB::table('log3_freeze_commands')
                ->where('id', $body['command_id'])
                ->where('machine_id', $machine->id)
                ->lockForUpdate()
                ->first();
            if (!$command || (int) $body['machine_id'] !== (int) $machine->id
                || (int) $body['entry_mapping_id'] !== (int) $command->entry_mapping_id
                || (int) $body['node_id'] !== (int) $command->node_id
                || !$this->rowsWithinCommandScope($rows, $body, $command, $payloadStart, $payloadEnd)) {
                return ['slice_id' => null, 'hash_ok' => false, 'existing_slice' => false];
            }

            $existing = DB::table('log3_evidence_slices')->where('command_id', $command->id)->first();
            if ($existing) {
                $computed = DestlogHash::forRows($rows);
                return [
                    'slice_id' => (int) $existing->id,
                    'hash_ok' => hash_equals((string) $existing->sha256, $computed)
                        && hash_equals($computed, strtolower((string) $body['sha256'])),
                    'existing_slice' => true,
                ];
            }
            if ($command->status !== 'pending') {
                return ['slice_id' => null, 'hash_ok' => false, 'existing_slice' => false];
            }

            $node = Server::query()->where('machine_id', $machine->id)->find($body['node_id']);
            if (!$node || !ServerService::isMachineDeliverable($node)) {
                return ['slice_id' => null, 'hash_ok' => false, 'existing_slice' => false];
            }

            $computed = DestlogHash::forRows($rows);
            if (!hash_equals(strtolower((string) $body['sha256']), $computed)) {
                return ['slice_id' => null, 'hash_ok' => false, 'existing_slice' => false];
            }
            // F-D-03-30: one expiry value for the slice and its rows.
            $evidenceExpiresAt = $received->addHours((int) config('log3.evidence_ttl_hours', 24))->toDateTimeString();
            $sliceId = DB::table('log3_evidence_slices')->insertGetId([
                'command_id' => $command->id,
                'machine_id' => $machine->id,
                'node_id' => $body['node_id'],
                'agent_generation' => $body['agent_generation'],
                'entry_mapping_id' => $command->entry_mapping_id,
                'entry_mapping_version' => $command->entry_mapping_version,
                'window_start_utc' => $payloadStart->toDateTimeString(),
                'window_end_utc' => $payloadEnd->toDateTimeString(),
                'row_count' => $count,
                'sha256' => $computed,
                'freeze_reason' => $command->reason,
                'operator' => $command->issued_by,
                'received_at' => $received->toDateTimeString(),
                'expires_at' => $evidenceExpiresAt,
                'extended_reason' => null,
                'deleted_at' => null,
            ]);
            // F-P-10-01: chunked multi-row insert (500/chunk) instead of
            // one INSERT per evidence row inside the transaction.
            $insertRows = [];
            foreach ($rows as $row) {
                $insertRows[] = [
                    'slice_id' => $sliceId,
                    'window_start_utc' => $this->strictUtcTimestamp($row['window_start_utc'])->toDateTimeString(),
                    'node_id' => $row['node_id'],
                    'user_id' => $row['user_id'],
                    'agent_generation' => $row['agent_generation'],
                    'dest_domain' => $row['dest_domain'],
                    'dest_ip' => $row['dest_ip'],
                    'dest_port' => $row['dest_port'],
                    'fact_source' => $row['fact_source'],
                    'sessions' => $row['sessions'],
                    'established' => $row['established'],
                    'dial_fail' => $row['dial_fail'],
                    'bytes_up' => $row['bytes_up'],
                    'bytes_down' => $row['bytes_down'],
                    'evidence_quality' => $row['evidence_quality'],
                    'overflow' => $row['overflow'],
                    'omitted_count' => $row['omitted_count'],
                    'category' => $row['category'],
                    'expires_at' => $evidenceExpiresAt,
                ];
            }
            foreach (array_chunk($insertRows, 500) as $chunk) {
                DB::table('log3_evidence_rows')->insert($chunk);
            }
            $this->audit('agent', (string) $machine->id, 'ingest', 'slice', (string) $sliceId,
                ['command_id' => $command->id], null);
            return ['slice_id' => $sliceId, 'hash_ok' => true, 'existing_slice' => false];
        });

        return response()->json([
            'slice_id' => $result['slice_id'],
            'received_rows' => $count,
            'hash_ok' => $result['hash_ok'],
            'existing_slice' => $result['existing_slice'],
        ]);
    }

    public function ack(Request $request, int $id): JsonResponse
    {
        $machine = $request->attributes->get('machine_info');
        $body = $request->validate([
            'status' => ['required', 'string', 'in:uploaded,failed'],
            'slice_id' => ['nullable', 'integer'],
            'detail' => ['nullable', 'string', 'max:2000'],
        ]);
        $result = DB::transaction(function () use ($id, $body, $machine): array {
            $command = DB::table('log3_freeze_commands')
                ->where('id', $id)
                ->where('machine_id', $machine->id)
                ->lockForUpdate()
                ->first();
            if (!$command) {
                return ['status' => 404, 'body' => ['message' => 'Command not found']];
            }

            $existingSlice = DB::table('log3_evidence_slices')
                ->where('command_id', $command->id)
                ->first();
            if ($existingSlice && $body['status'] === 'failed') {
                return ['status' => 409, 'body' => ['message' => 'A slice already exists for command']];
            }

            $sliceId = $body['slice_id'] ?? null;
            if (($body['status'] === 'uploaded' && $sliceId === null)
                || ($body['status'] === 'failed' && $sliceId !== null)) {
                return ['status' => 422, 'body' => ['message' => 'Invalid slice_id for command status']];
            }
            if ($body['status'] === 'uploaded') {
                if (!$existingSlice || (int) $existingSlice->id !== (int) $sliceId) {
                    return ['status' => 422, 'body' => ['message' => 'Slice not found for command']];
                }
            }

            if ($command->status === $body['status']
                && ($body['status'] === 'failed' || (int) $command->slice_id === (int) $sliceId)) {
                return ['status' => 200, 'body' => ['command_id' => $id, 'status' => $body['status']]];
            }
            if ($command->status !== 'pending') {
                return ['status' => 409, 'body' => ['message' => 'Command is no longer pending']];
            }

            DB::table('log3_freeze_commands')->where('id', $command->id)->update([
                'status' => $body['status'],
                'slice_id' => $sliceId,
                'ack_detail' => $body['detail'] ?? null,
                'updated_at' => now('UTC')->toDateTimeString(),
            ]);
            $this->audit('agent', (string) $machine->id, 'ack', 'freeze_command', (string) $command->id,
                ['status' => $body['status'], 'slice_id' => $sliceId], null);
            return ['status' => 200, 'body' => ['command_id' => $id, 'status' => $body['status']]];
        });

        return response()->json($result['body'], $result['status']);
    }

    /**
     * @return list<array{
     *     window_start_utc: string,
     *     node_id: int,
     *     user_id: int,
     *     agent_generation: int,
     *     dest_domain: string,
     *     dest_ip: string,
     *     dest_port: int,
     *     fact_source: string,
     *     sessions: int,
     *     established: int,
     *     dial_fail: int,
     *     bytes_up: int,
     *     bytes_down: int,
     *     evidence_quality: int,
     *     overflow: bool,
     *     omitted_count: int,
     *     category: string,
     *     entry_mapping_id?: int,
     *     entry_mapping_version?: int|string
     * }>|null
     */
    private function validatedRows(mixed $rows): ?array
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            return null;
        }

        $validated = [];
        $integerFields = [
            'node_id', 'user_id', 'agent_generation', 'dest_port', 'sessions',
            'established', 'dial_fail', 'bytes_up', 'bytes_down', 'evidence_quality', 'omitted_count',
        ];
        $integerColumnTypes = [
            'node_id' => 'int',
            'user_id' => 'unsigned_bigint',
            'agent_generation' => 'int',
            'dest_port' => 'unsigned_int',
            'sessions' => 'unsigned_bigint',
            'established' => 'unsigned_bigint',
            'dial_fail' => 'unsigned_bigint',
            'bytes_up' => 'unsigned_bigint',
            'bytes_down' => 'unsigned_bigint',
            'evidence_quality' => 'unsigned_int',
            'omitted_count' => 'unsigned_bigint',
        ];
        $factSources = ['requested_domain', 'requested_ip', 'resolved_ip', 'sni_observed', 'dns_query'];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                return null;
            }
            foreach (['window_start_utc', ...$integerFields, 'dest_domain', 'dest_ip', 'fact_source', 'overflow', 'category'] as $field) {
                if (!array_key_exists($field, $row)) {
                    return null;
                }
            }
            if (!is_string($row['window_start_utc'])) {
                return null;
            }
            try {
                CarbonImmutable::parse($row['window_start_utc'], 'UTC');
            } catch (\Throwable) {
                return null;
            }
            foreach ($integerFields as $field) {
                if (!is_int($row[$field]) || $row[$field] < 0
                    || !$this->fitsDatabaseIntegerColumn($row[$field], $integerColumnTypes[$field])) {
                    return null;
                }
            }
            if ($row['dest_port'] > 65535
                || !is_string($row['dest_domain']) || mb_strlen($row['dest_domain']) > 255
                || !is_string($row['dest_ip']) || mb_strlen($row['dest_ip']) > 64
                || !$this->isValidDestIp($row['dest_ip'])
                || !is_string($row['fact_source']) || !in_array($row['fact_source'], $factSources, true)
                || !is_bool($row['overflow'])
                || !is_string($row['category']) || mb_strlen($row['category']) > 64) {
                return null;
            }
            if (array_key_exists('entry_mapping_id', $row)
                && (!is_int($row['entry_mapping_id'])
                    || !$this->fitsDatabaseIntegerColumn($row['entry_mapping_id'], 'unsigned_bigint'))) {
                return null;
            }
            if (array_key_exists('entry_mapping_version', $row)
                && !is_int($row['entry_mapping_version'])
                && (!is_string($row['entry_mapping_version']) || !is_numeric($row['entry_mapping_version']))) {
                return null;
            }

            $validated[] = $row;
        }

        return $validated;
    }

    /** F-P-10-04: dest_ip must be an IP literal (empty = unknown). */
    private function isValidDestIp(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        return $value === '' || filter_var($value, FILTER_VALIDATE_IP) !== false;
    }

    // F-P-10-04 (partial): dest_domain is NOT format-validated — it is
    // an opaque evidence string whose exact bytes feed DestlogHash
    // (pinned by Log3DestlogEvidenceTest: '<tag>&example.test' must
    // ingest with hash_ok=true). Only dest_ip is format-checked.

    private function fitsDatabaseIntegerColumn(mixed $value, string $columnType): bool
    {
        if (is_string($value)) {
            $validated = filter_var($value, FILTER_VALIDATE_INT);
            if ($validated === false) {
                return false;
            }
            $value = $validated;
        }
        if (!is_int($value)) {
            return false;
        }

        return match ($columnType) {
            'int' => $value >= -2147483648 && $value <= 2147483647,
            'unsigned_int' => $value >= 0 && $value <= 4294967295,
            'unsigned_bigint' => $value >= 0,
            default => false,
        };
    }

    private function rowsWithinCommandScope(
        array $rows,
        array $body,
        object $command,
        CarbonImmutable $payloadStart,
        CarbonImmutable $payloadEnd,
    ): bool
    {
        try {
            $start = CarbonImmutable::parse((string) $command->window_start_utc, 'UTC')->utc();
            $end = CarbonImmutable::parse((string) $command->window_end_utc, 'UTC')->utc();
            if (!$payloadStart->equalTo($start) || !$payloadEnd->equalTo($end)) {
                return false;
            }

            $userIds = json_decode((string) $command->user_ids, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($userIds)) {
                return false;
            }
            $userIds = array_map(static fn (mixed $userId): int => (int) $userId, $userIds);

            $mapping = DB::table('log3_entry_mappings')
                ->where('id', $command->entry_mapping_id)
                ->first();
            if (!$mapping) {
                return false;
            }
            $aliases = json_decode((string) $mapping->alias_set, true);
            $nodeIds = is_array($aliases) && is_array($aliases['node_ids'] ?? null)
                ? array_map(static fn (mixed $nodeId): int => (int) $nodeId, $aliases['node_ids'])
                : [];
            $mappingContainsNode = in_array((int) $command->node_id, $nodeIds, true);
            $mappingMatchesMachine = (int) $mapping->machine_id === (int) $command->machine_id;
            if (!$mappingContainsNode || !$mappingMatchesMachine) {
                return false;
            }

            foreach ($rows as $row) {
                $window = $this->strictUtcTimestamp($row['window_start_utc']);
                if (!$window
                    || (int) $row['node_id'] !== (int) $command->node_id
                    || !in_array((int) $row['user_id'], $userIds, true)
                    || (int) $row['agent_generation'] !== (int) $body['agent_generation']
                    || $window->lt($start)
                    || !$window->lt($end)) {
                    return false;
                }
            }
        } catch (\JsonException|\InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * F-P-10-03: a stored row with malformed user_ids JSON must degrade
     * to an empty list instead of turning the whole commands() pull
     * into a 500; rowsWithinCommandScope() already fails closed on
     * the same decode, so both paths now share that口径.
     */
    private function decodeUserIds(mixed $raw): array
    {
        try {
            $decoded = json_decode((string) $raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return [];
        }
        return is_array($decoded) ? $decoded : [];
    }

    private function strictUtcTimestamp(string $value): ?CarbonImmutable
    {
        if (!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/', $value)) {
            return null;
        }
        try {
            $parsed = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $value, 'UTC');
            if (!$parsed || $parsed->format('Y-m-d\TH:i:s\Z') !== $value) {
                return null;
            }

            return $parsed;
        } catch (\Throwable) {
            return null;
        }
    }

    private function utc(string $value): string
    {
        return CarbonImmutable::parse($value, 'UTC')->format('Y-m-d\TH:i:s\Z');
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
}
