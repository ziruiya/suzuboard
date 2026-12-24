<?php

namespace App\Services\Log3;

use App\Models\Server;
use App\Models\ServerMachine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema as DatabaseSchema;

/**
 * BrowseLog ingest protocol (design v2 SS5.2/SS5.3).
 *
 * Agents push one sealed hour per (node, hour) in one or more parts.
 * Parts land in browse_stage_* and are applied only when the full set
 * is present and its recomputed fingerprint matches the declared
 * full_sha256; application is a single transaction that also writes
 * the browse_ingest_log fingerprint ledger row. A re-push of an
 * applied hour is acked "duplicate" when the fingerprint matches and
 * rejected as a dispute when it does not (facts are merged across
 * nodes and cannot be un-merged, so a differing re-push is never
 * silently dropped or overwritten; SS5.3 repair is the only way back).
 *
 * L1 (construction ruling): the first received part's declaration
 * (total_parts/total_rows/full_sha) is authoritative for a staging
 * session; a later part declaring different totals is rejected.
 * A repeated part with the same part_sha is idempotent; with a
 * different part_sha it is rejected as a dispute.
 *
 * L3 (construction ruling): the authoritative machine<->node mapping
 * is the panel node registry itself, v2_server.machine_id (the same
 * registry the destlog ingest checks). log3_entry_mappings alias sets
 * are a LOG-3 grouping overlay, not an ownership record. The registry
 * is maintained through the existing panel server management; a node
 * reassigned to another machine simply starts failing this check.
 *
 * P2-2 (review 2026-12-11): ownership alone is not admission. The
 * node must also be on the LOG3_BROWSE_NODES whitelist (config
 * log3.browse_nodes -- the same list that drives the SS7.1 reconcile
 * grid), checked right after ownership for batches and repair
 * reports alike. The list is the panel-side export admission gate
 * of design SS5.1: only destination-observable nodes are listed, so
 * a relay or entry node whose exporter is switched on by mistake
 * (its next-hop addresses would otherwise be silently stored as
 * user destinations) is refused wholesale, with an audit row. The
 * gate fails closed: an empty whitelist admits nobody.
 */
class BrowseLogIngest
{
    public const MAX_PART_ROWS = 20000;
    public const MAX_REPAIR_UNAVAILABLE_HOURS = 168;

    /** @return array{status:int, body:array<string,mixed>} */
    public function handle(ServerMachine $machine, array $payload): array
    {
        $now = CarbonImmutable::now('UTC');

        // Repair-report-only payload: no hour fields, just the agent
        // telling us previously requested repair hours are gone from
        // its ring. Ownership is still enforced.
        if (!array_key_exists('hour_start_utc', $payload)) {
            return $this->handleRepairReport($machine, $payload, $now);
        }

        $nodeId = (int) ($payload['node_id'] ?? 0);
        if (!$this->nodeBelongsToMachine($machine, $nodeId)) {
            $this->audit('agent', (string) $machine->id, 'ingest', 'browse_hour',
                $nodeId . ':' . (int) ($payload['hour_start_utc'] ?? 0),
                ['outcome' => 'denied_node_ownership', 'node_id' => $nodeId], null);

            return $this->reply(403, ['status' => 'rejected', 'reason' => 'node_not_owned_by_machine'], $nodeId);
        }
        if (!$this->nodeWhitelisted($nodeId)) {
            $this->audit('agent', (string) $machine->id, 'ingest', 'browse_hour',
                $nodeId . ':' . (int) ($payload['hour_start_utc'] ?? 0),
                ['outcome' => 'denied_node_not_whitelisted', 'node_id' => $nodeId], null);

            return $this->reply(403, ['status' => 'rejected', 'reason' => 'node_not_whitelisted'], $nodeId);
        }

        $hourTs = $payload['hour_start_utc'];
        $boundsError = $this->hourBoundsError(is_int($hourTs) ? $hourTs : -1, $now);
        if ($boundsError !== null) {
            $this->audit('agent', (string) $machine->id, 'ingest', 'browse_hour', $nodeId . ':' . $hourTs,
                ['outcome' => 'rejected', 'reason' => $boundsError, 'node_id' => $nodeId], null);

            return $this->reply(422, ['status' => 'rejected', 'reason' => $boundsError], $nodeId);
        }

        $partNo = (int) ($payload['part_no'] ?? 0);
        $totalParts = (int) ($payload['total_parts'] ?? 0);
        $totalRows = (int) ($payload['total_rows'] ?? -1);
        if ($partNo < 1 || $totalParts < 1 || $totalParts > 512 || $partNo > $totalParts || $totalRows < 0) {
            return $this->reply(422, ['status' => 'rejected', 'reason' => 'invalid_part_declaration'], $nodeId);
        }

        $rows = $this->validatedRows($payload['rows'] ?? null);
        if ($rows === null) {
            return $this->reply(422, ['status' => 'rejected', 'reason' => 'invalid_rows'], $nodeId);
        }

        $partSha = BrowseHash::forRows($rows);
        if (!hash_equals($partSha, strtolower((string) ($payload['part_sha256'] ?? '')))) {
            $this->audit('agent', (string) $machine->id, 'ingest', 'browse_hour', $nodeId . ':' . $hourTs,
                ['outcome' => 'rejected', 'reason' => 'part_sha_mismatch', 'node_id' => $nodeId], null);

            return $this->reply(422, ['status' => 'rejected', 'reason' => 'part_sha_mismatch'], $nodeId);
        }

        $fullSha = strtolower((string) ($payload['full_sha256'] ?? ''));

        // F-P-22-21: serialize the check-and-stage sequence per
        // (node, hour). The applied check, the first-part authority check
        // and the staged-part count were previously check-then-act outside
        // any lock, so concurrent pushes could both pass and one died on
        // the ledger unique key instead of getting the duplicate ack (or
        // the part count was inflated into a premature assembly check).
        // A per-(node,hour) lock row taken FOR UPDATE inside the
        // transaction makes concurrent pushes queue on the row; the loser
        // then observes the winner's committed state. Staging keeps its
        // own commit (a failed apply must leave staging intact, SS5.2),
        // so the assembly/apply phase below re-takes the lock and
        // re-checks the ledger before applying.
        $earlyReply = DB::transaction(function () use ($machine, $nodeId, $hourTs, $partNo, $totalParts, $totalRows, $fullSha, $partSha, $rows, $now): ?array {
            $this->lockHour($nodeId, $hourTs);

            // Already applied? Fingerprint decides duplicate vs dispute.
            $appliedReply = $this->appliedReply($machine, $nodeId, $hourTs, $totalRows, $fullSha);
            if ($appliedReply !== null) {
                return $appliedReply;
            }

            // Stage the part (L1 rules in the class docblock).
            $stageResult = $this->stagePart($machine, $nodeId, $hourTs, $partNo, $totalParts, $totalRows, $fullSha, $partSha, $rows, $now);
            if ($stageResult !== null) {
                return $stageResult;
            }

            $stagedParts = DB::table('browse_stage_parts')
                ->where('node_id', $nodeId)->where('hour_ts', $hourTs)->count();
            if ($stagedParts < $totalParts) {
                return $this->reply(200, [
                    'status' => 'staged',
                    'received_parts' => $stagedParts,
                    'total_parts' => $totalParts,
                ], $nodeId);
            }

            return null; // complete set staged; assembly phase follows
        });
        if ($earlyReply !== null) {
            return $earlyReply;
        }

        return DB::transaction(function () use ($machine, $nodeId, $hourTs, $totalRows, $fullSha, $now): array {
            $this->lockHour($nodeId, $hourTs);

            // A concurrent push may have applied the hour while this one
            // waited on the lock: the ledger decides duplicate vs dispute.
            $appliedReply = $this->appliedReply($machine, $nodeId, $hourTs, $totalRows, $fullSha);
            if ($appliedReply !== null) {
                return $appliedReply;
            }

            // Complete set: verify staged row count and fingerprint before
            // anything is applied. Failure voids the whole staging session.
            $stagedRows = $this->stagedRows($nodeId, $hourTs);
            if (count($stagedRows) !== $totalRows
                || !hash_equals(BrowseHash::forRows($stagedRows), $fullSha)) {
                DB::transaction(function () use ($nodeId, $hourTs): void {
                    DB::table('browse_stage_rows')->where('node_id', $nodeId)->where('hour_ts', $hourTs)->delete();
                    DB::table('browse_stage_parts')->where('node_id', $nodeId)->where('hour_ts', $hourTs)->delete();
                });
                $this->audit('agent', (string) $machine->id, 'ingest', 'browse_hour', $nodeId . ':' . $hourTs, [
                    'outcome' => 'rejected', 'reason' => 'assembled_fingerprint_mismatch',
                    'node_id' => $nodeId, 'staged_rows' => count($stagedRows), 'declared_rows' => $totalRows,
                ], null);
                Log::warning('browse-log assembled set failed fingerprint verification; staging voided', [
                    'event' => 'browse_ingest_verify_failed', 'node_id' => $nodeId, 'hour_ts' => $hourTs,
                ]);

                return $this->reply(422, ['status' => 'rejected', 'reason' => 'assembled_fingerprint_mismatch'], $nodeId);
            }

            $this->apply($machine, $nodeId, $hourTs, $totalRows, $fullSha, $stagedRows, $now);

            return $this->reply(200, ['status' => 'applied'], $nodeId);
        });
    }

    /**
     * F-P-22-21: take the per-(node, hour) serialization row FOR UPDATE.
     * Must be called inside a transaction; concurrent pushes for the same
     * hour queue on this row and observe each other's committed state.
     */
    private function lockHour(int $nodeId, int $hourTs): void
    {
        DB::table('browse_ingest_locks')->insertOrIgnore([
            'node_id' => $nodeId, 'hour_ts' => $hourTs,
        ]);
        DB::table('browse_ingest_locks')
            ->where('node_id', $nodeId)->where('hour_ts', $hourTs)
            ->lockForUpdate()->first();
    }

    /**
     * The reply for an already-applied hour (duplicate when the declared
     * fingerprint matches, dispute when it does not), or null when the
     * hour has not been applied.
     *
     * @return array{status:int, body:array<string,mixed>}|null
     */
    private function appliedReply(ServerMachine $machine, int $nodeId, int $hourTs,
        int $totalRows, string $fullSha): ?array
    {
        $applied = DB::table('browse_ingest_log')
            ->where('node_id', $nodeId)->where('hour_ts', $hourTs)->first();
        if (!$applied) {
            return null;
        }
        if ((int) $applied->row_count === $totalRows
            && hash_equals((string) $applied->payload_sha, $fullSha)) {
            return $this->reply(200, ['status' => 'duplicate'], $nodeId);
        }
        $this->audit('agent', (string) $machine->id, 'ingest', 'browse_hour', $nodeId . ':' . $hourTs, [
            'outcome' => 'dispute',
            'node_id' => $nodeId,
            'applied_row_count' => (int) $applied->row_count,
            'applied_sha' => (string) $applied->payload_sha,
            'declared_row_count' => $totalRows,
            'declared_sha' => $fullSha,
        ], null);
        Log::warning('browse-log dispute: re-push fingerprint differs from applied hour', [
            'event' => 'browse_ingest_dispute', 'node_id' => $nodeId, 'hour_ts' => $hourTs,
        ]);

        return $this->reply(409, ['status' => 'dispute', 'reason' => 'fingerprint_differs_from_applied'], $nodeId);
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function handleRepairReport(ServerMachine $machine, array $payload, CarbonImmutable $now): array
    {
        $nodeId = (int) ($payload['node_id'] ?? 0);
        if (!$this->nodeBelongsToMachine($machine, $nodeId)) {
            return $this->reply(403, ['status' => 'rejected', 'reason' => 'node_not_owned_by_machine'], $nodeId);
        }
        if (is_array($payload['repair_unavailable'] ?? null)
            && count($payload['repair_unavailable']) > self::MAX_REPAIR_UNAVAILABLE_HOURS) {
            return $this->reply(422, ['status' => 'rejected', 'reason' => 'repair_unavailable_too_many'], $nodeId);
        }
        if (!$this->nodeWhitelisted($nodeId)) {
            $hours = $payload['repair_unavailable'] ?? [];
            if (is_array($hours)) {
                foreach ($hours as $hourTs) {
                    if (is_int($hourTs)) {
                        $this->audit('agent', (string) $machine->id, 'ingest', 'browse_hour',
                            $nodeId . ':' . $hourTs,
                            ['outcome' => 'denied_node_not_whitelisted', 'node_id' => $nodeId], null);
                    }
                }
            }

            return $this->reply(403, ['status' => 'rejected', 'reason' => 'node_not_whitelisted'], $nodeId);
        }
        $hours = $payload['repair_unavailable'] ?? [];
        if (is_array($hours)) {
            foreach ($hours as $hourTs) {
                if (!is_int($hourTs) || $this->hourBoundsError($hourTs, $now) !== null) {
                    continue;
                }
                $deleted = DB::table('browse_repair_requests')
                    ->where('node_id', $nodeId)->where('hour_ts', $hourTs)->delete();
                if ($deleted > 0) {
                    $this->audit('agent', (string) $machine->id, 'ingest', 'browse_hour', $nodeId . ':' . $hourTs, [
                        'outcome' => 'repair_unavailable', 'node_id' => $nodeId, 'hour_ts' => $hourTs,
                    ], null);
                }
            }
        }

        return $this->reply(200, ['status' => 'repair_noted'], $nodeId);
    }

    private function nodeBelongsToMachine(ServerMachine $machine, int $nodeId): bool
    {
        if ($nodeId < 1 || !DatabaseSchema::hasTable('v2_server')) {
            return false;
        }

        return Server::query()->where('machine_id', $machine->id)->where('id', $nodeId)->exists();
    }

    private function nodeWhitelisted(int $nodeId): bool
    {
        foreach ((array) config('log3.browse_nodes', []) as $entry) {
            if (is_array($entry) && (int) ($entry['node_id'] ?? 0) === $nodeId) {
                return true;
            }
        }

        return false;
    }

    private function hourBoundsError(int $hourTs, CarbonImmutable $now): ?string
    {
        if ($hourTs < 0 || $hourTs % 3600 !== 0) {
            return 'hour_not_aligned';
        }
        // Only sealed (fully past) hours are accepted.
        if ($hourTs + 3600 > $now->timestamp) {
            return 'hour_not_sealed';
        }
        $days = max(1, (int) config('log3.retention_days', 7));
        if ($hourTs < $now->timestamp - $days * 86400) {
            return 'hour_beyond_retention';
        }

        return null;
    }

    /**
     * @return list<array{u:int,d:string,k:int,f:int,l:int}>|null
     */
    private function validatedRows(mixed $rows): ?array
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_PART_ROWS) {
            return null;
        }
        $validated = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                return null;
            }
            foreach (['u', 'd', 'k', 'f', 'l'] as $field) {
                if (!array_key_exists($field, $row)) {
                    return null;
                }
            }
            if (!is_int($row['u']) || $row['u'] < 1
                || !is_string($row['d']) || $row['d'] === '' || mb_strlen($row['d']) > 255
                || !is_int($row['k']) || !in_array($row['k'], [0, 1], true)
                || !is_int($row['f']) || $row['f'] < 0 || $row['f'] > 3599
                || !is_int($row['l']) || $row['l'] < $row['f'] || $row['l'] > 3599) {
                return null;
            }
            // F-P-22-20: dest must be a destination-observable value of the
            // shape its kind declares (0=domain, 1=ip:port). Control bytes,
            // '|' and line breaks are refused outright: they would break the
            // canonical fingerprint rendering (F-P-22-19) and the display
            // surfaces the dictionary feeds.
            if (preg_match('/[\x00-\x20\x7F|]/', $row['d'])
                || !$this->destMatchesKind($row['d'], $row['k'])) {
                return null;
            }
            $key = $row['u'] . '|' . $row['d'] . '|' . $row['k'];
            if (isset($seen[$key])) {
                return null; // one lite row per (user, dest, kind) per part
            }
            $seen[$key] = true;
            $validated[] = [
                'u' => $row['u'], 'd' => $row['d'], 'k' => $row['k'],
                'f' => $row['f'], 'l' => $row['l'],
            ];
        }

        return $validated;
    }

    /**
     * F-P-22-20 shape check, matching the exporter forms: kind 0 is a
     * domain (dot-separated LDH labels, at least one dot, alphabetic TLD),
     * kind 1 is an IP literal with an optional :port suffix (bracketed
     * for IPv6). A bare IP literal is not a kind-0 domain.
     */
    private function destMatchesKind(string $dest, int $kind): bool
    {
        if ($kind === 1) {
            $host = $dest;
            if (str_starts_with($dest, '[')) {
                if (!preg_match('/\A\[([^\]]+)\](?::([0-9]{1,5}))?\z/', $dest, $m)) {
                    return false;
                }
                $host = $m[1];
                if (($m[2] ?? '') !== '' && (int) $m[2] > 65535) {
                    return false;
                }

                return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
            }
            if (substr_count($dest, ':') > 1) {
                return false; // unbracketed IPv6 is not an accepted form
            }
            if (str_contains($dest, ':')) {
                [$host, $port] = explode(':', $dest, 2);
                if (!preg_match('/\A[0-9]{1,5}\z/', $port) || (int) $port > 65535) {
                    return false;
                }
            }

            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        }

        if (filter_var($dest, FILTER_VALIDATE_IP) !== false) {
            return false; // an IP literal must travel as kind 1
        }
        if (!str_contains($dest, '.') || str_starts_with($dest, '.') || str_ends_with($dest, '.')) {
            return false;
        }
        foreach (explode('.', $dest) as $label) {
            if (!preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i', $label)) {
                return false;
            }
        }
        $tld = substr($dest, strrpos($dest, '.') + 1);

        return preg_match('/\A[a-z]{2,}\z/i', $tld) === 1;
    }

    /**
     * Stage one part. Returns a reply array when the part must be
     * rejected, or null when staging succeeded (including the
     * idempotent same-sha repeat).
     *
     * @param list<array{u:int,d:string,k:int,f:int,l:int}> $rows
     * @return array{status:int, body:array<string,mixed>}|null
     */
    private function stagePart(ServerMachine $machine, int $nodeId, int $hourTs, int $partNo,
        int $totalParts, int $totalRows, string $fullSha, string $partSha, array $rows,
        CarbonImmutable $now): ?array
    {
        // F-P-22-21: this check runs under handle()'s per-(node,hour)
        // lock; lockForUpdate on the staged parts keeps the first-part
        // authority check and the insert below in one serial order.
        $existing = DB::table('browse_stage_parts')
            ->where('node_id', $nodeId)->where('hour_ts', $hourTs)
            ->orderBy('received_at')->orderBy('part_no')->lockForUpdate()->get();

        if ($existing->isNotEmpty()) {
            $first = $existing->first();
            if ((int) $first->total_parts !== $totalParts
                || (int) $first->total_rows !== $totalRows
                || (string) $first->full_sha !== $fullSha) {
                $this->audit('agent', (string) $machine->id, 'ingest', 'browse_hour', $nodeId . ':' . $hourTs, [
                    'outcome' => 'rejected', 'reason' => 'totals_mismatch_first_part_authoritative',
                    'node_id' => $nodeId, 'part_no' => $partNo,
                ], null);

                return $this->reply(422, ['status' => 'rejected', 'reason' => 'totals_mismatch'], $nodeId);
            }
            $samePart = $existing->firstWhere('part_no', $partNo);
            if ($samePart) {
                if (hash_equals((string) $samePart->part_sha, $partSha)) {
                    return null; // idempotent repeat of an already staged part
                }
                $this->audit('agent', (string) $machine->id, 'ingest', 'browse_hour', $nodeId . ':' . $hourTs, [
                    'outcome' => 'rejected', 'reason' => 'part_sha_conflict',
                    'node_id' => $nodeId, 'part_no' => $partNo,
                ], null);

                return $this->reply(409, ['status' => 'dispute', 'reason' => 'part_sha_conflict'], $nodeId);
            }
        }

        DB::transaction(function () use ($nodeId, $hourTs, $partNo, $totalParts, $totalRows, $fullSha, $partSha, $rows, $now): void {
            DB::table('browse_stage_parts')->insert([
                'node_id' => $nodeId, 'hour_ts' => $hourTs, 'part_no' => $partNo,
                'part_sha' => $partSha, 'total_parts' => $totalParts,
                'total_rows' => $totalRows, 'full_sha' => $fullSha,
                'received_at' => $now->timestamp,
            ]);
            foreach (array_chunk($rows, 1000) as $chunk) {
                DB::table('browse_stage_rows')->insertOrIgnore(array_map(
                    static fn (array $row): array => [
                        'node_id' => $nodeId, 'hour_ts' => $hourTs,
                        'user_id' => $row['u'], 'dest' => $row['d'], 'kind' => $row['k'],
                        'first_off' => $row['f'], 'last_off' => $row['l'],
                    ], $chunk));
            }
        });

        return null;
    }

    /**
     * @return list<array{u:int,d:string,k:int,f:int,l:int}>
     */
    private function stagedRows(int $nodeId, int $hourTs): array
    {
        return DB::table('browse_stage_rows')
            ->where('node_id', $nodeId)->where('hour_ts', $hourTs)
            ->get(['user_id', 'dest', 'kind', 'first_off', 'last_off'])
            ->map(static fn (object $row): array => [
                'u' => (int) $row->user_id, 'd' => (string) $row->dest, 'k' => (int) $row->kind,
                'f' => (int) $row->first_off, 'l' => (int) $row->last_off,
            ])->all();
    }

    /**
     * Single-transaction application (design v2 SS5.2 step 4): the
     * ingest ledger row, dictionary rows and fact rows commit together
     * or not at all; the SS7 orphan-dest sweep depends on this.
     *
     * @param list<array{u:int,d:string,k:int,f:int,l:int}> $rows
     */
    private function apply(ServerMachine $machine, int $nodeId, int $hourTs, int $totalRows,
        string $fullSha, array $rows, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($machine, $nodeId, $hourTs, $totalRows, $fullSha, $rows, $now): void {
            DB::table('browse_ingest_log')->insert([
                'node_id' => $nodeId, 'hour_ts' => $hourTs,
                'row_count' => $totalRows, 'payload_sha' => $fullSha,
                'received_at' => $now->timestamp,
            ]);
            $destIds = [];
            foreach ($rows as $row) {
                // F-P-22-22: the dictionary key is (dest, kind). Keying the
                // cache or the lookup by dest alone merged facts of the
                // other kind into whichever dictionary row came first.
                $destKey = $row['d'] . "\0" . $row['k'];
                if (!isset($destIds[$destKey])) {
                    DB::table('browse_dests')->insertOrIgnore([
                        'dest' => $row['d'], 'kind' => $row['k'],
                    ]);
                    $destIds[$destKey] = (int) DB::table('browse_dests')
                        ->where('dest', $row['d'])->where('kind', $row['k'])->value('id');
                }
                $inserted = DB::table('browse_facts')->insertOrIgnore([
                    'user_id' => $row['u'], 'hour_ts' => $hourTs,
                    'dest_id' => $destIds[$destKey],
                    'first_off' => $row['f'], 'last_off' => $row['l'],
                ]);
                if ($inserted === 0) {
                    // Same user/hour/dest already contributed by another
                    // node: merge (offsets widen).
                    DB::table('browse_facts')
                        ->where('user_id', $row['u'])->where('hour_ts', $hourTs)
                        ->where('dest_id', $destIds[$destKey])
                        ->update([
                            'first_off' => DB::raw('CASE WHEN first_off > ' . $row['f'] . ' THEN ' . $row['f'] . ' ELSE first_off END'),
                            'last_off' => DB::raw('CASE WHEN last_off < ' . $row['l'] . ' THEN ' . $row['l'] . ' ELSE last_off END'),
                        ]);
                }
            }
            DB::table('browse_stage_rows')->where('node_id', $nodeId)->where('hour_ts', $hourTs)->delete();
            DB::table('browse_stage_parts')->where('node_id', $nodeId)->where('hour_ts', $hourTs)->delete();
            DB::table('browse_repair_requests')->where('node_id', $nodeId)->where('hour_ts', $hourTs)->delete();
            $this->audit('agent', (string) $machine->id, 'ingest', 'browse_hour', $nodeId . ':' . $hourTs, [
                'outcome' => 'applied', 'node_id' => $nodeId,
                'row_count' => $totalRows, 'payload_sha' => $fullSha,
            ], null);
        });
    }

    /** @return list<int> */
    private function pendingRepairs(int $nodeId): array
    {
        if (!DatabaseSchema::hasTable('browse_repair_requests')) {
            return [];
        }

        return DB::table('browse_repair_requests')
            ->where('node_id', $nodeId)->orderBy('hour_ts')
            ->pluck('hour_ts')->map(static fn ($h): int => (int) $h)->all();
    }

    /**
     * Include pending repair hours when the node is known (SS5.1/SS5.3).
     *
     * @return array{status:int, body:array<string,mixed>}
     */
    private function reply(int $status, array $body, ?int $nodeId = null): array
    {
        if ($nodeId !== null) {
            $body += ['pending_repairs' => $this->pendingRepairs($nodeId)];
        }

        return ['status' => $status, 'body' => $body];
    }

    private function audit(string $actorType, ?string $actorId, string $action, string $targetType,
        string $targetId, mixed $scope, ?string $reason): void
    {
        if (!DatabaseSchema::hasTable('log3_access_audit')) {
            return;
        }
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
