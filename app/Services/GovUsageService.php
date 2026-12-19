<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class GovUsageService
{
    /**
     * Event byte provenance (suzu_gov_usage_events.bytes_basis).
     * BASIS_RAW: amounts verified as real traffic bytes from the inbox
     * payload. BASIS_UNVERIFIED: amounts not proven real (rate-multiplied
     * legacy rows, projector fallbacks). Rule v2 R2 (GPT M-02):
     * enforcement may only sum BASIS_RAW events — an unverified amount
     * must never trigger, extend, or sustain a speed limit.
     */
    public const BASIS_RAW = 1;
    public const BASIS_UNVERIFIED = 2;

    /**
     * SB-GOV rule v2 (owner ruling 2026-12-09): governance usage is the
     * subscriber's REAL traffic — the bytes the node actually carried —
     * not the rate-multiplied billing deltas. The original inbox
     * payload of a batch holds the pre-multiplier per-user bytes in its
     * data map ({user_id: [up, down]}); the applied accounting deltas
     * remain the authority for WHICH users were charged (period
     * attribution, SB-TA-004), this map only supplies the amounts.
     * Verified against production: applied == raw x payload rate on
     * 54,575 (batch, user) pairs with zero mismatches.
     *
     * Returns the payload's data map, or null when the inbox row or a
     * usable payload is unavailable (callers fall back to the applied
     * deltas and count the fallback).
     */
    public function rawBatchData(string $batchIdentity): ?array
    {
        $payload = DB::table('suzu_traffic_batches')
            ->where('batch_hash', $batchIdentity)
            ->where('processor', TrafficBatchGuard::PROCESSOR_INBOX)
            ->value('payload');
        if (!is_string($payload) || $payload === '') {
            return null;
        }
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        $data = is_array($decoded) ? ($decoded['data'] ?? null) : null;

        return is_array($data) ? $data : null;
    }

    /**
     * The single validation boundary for one user's raw payload bytes
     * (rule v2 R3, GPT M-02-R1). Structure alone is not proof: both
     * elements must satisfy the same numeric contract the ingest path
     * enforces in UserService::validateTrafficData — numeric, integral,
     * non-negative, and within UserService::MAX_TRAFFIC_DELTA. Anything
     * else (strings, booleans, nested arrays, negatives, fractions,
     * out-of-range values) returns null, and the caller must treat the
     * user's amounts as unverified — never as BASIS_RAW. Legitimate
     * numeric representations per the protocol (ints, integral floats,
     * numeric strings) are accepted without lossy guessing; [0, 0] is
     * valid data. Shared by the projector and the raw backfill so the
     * trust boundary cannot drift between them.
     *
     * @return array{0: int, 1: int}|null [up, down] verified raw bytes
     */
    public function rawUserBytes(array $rawData, int $userId): ?array
    {
        $v = $rawData[$userId] ?? null;
        if (!is_array($v) || count($v) !== 2 || !is_numeric($v[0] ?? null) || !is_numeric($v[1] ?? null)) {
            return null;
        }
        $up = $v[0] + 0;
        $down = $v[1] + 0;
        if ($up != floor($up) || $down != floor($down) || $up < 0 || $down < 0
            || $up > UserService::MAX_TRAFFIC_DELTA || $down > UserService::MAX_TRAFFIC_DELTA) {
            return null;
        }

        return [(int) $up, (int) $down];
    }

    public function rolling24Hours(int $userId, ?int $now = null): array
    {
        $now ??= now()->timestamp;
        $row = DB::table('suzu_gov_usage_events')
            ->where('user_id', $userId)
            ->where('collected_to', '>', $now - 86400)
            ->where('collected_to', '<=', $now)
            ->selectRaw('COALESCE(SUM(bytes_up), 0) AS bytes_up, COALESCE(SUM(bytes_down), 0) AS bytes_down, COUNT(*) AS event_count')
            ->first();

        $up = (int) $row->bytes_up;
        $down = (int) $row->bytes_down;

        return ['bytes_up' => $up, 'bytes_down' => $down, 'bytes_total' => $up + $down, 'event_count' => (int) $row->event_count];
    }

    /**
     * Rolling 24h totals over verified-raw events only. This is the
     * enforcement-grade view of the same window: unverified amounts are
     * excluded so they can neither convict nor extend a limit.
     */
    public function rolling24HoursVerified(int $userId, ?int $now = null): array
    {
        $now ??= now()->timestamp;
        $row = DB::table('suzu_gov_usage_events')
            ->where('user_id', $userId)
            ->where('bytes_basis', self::BASIS_RAW)
            ->where('collected_to', '>', $now - 86400)
            ->where('collected_to', '<=', $now)
            ->selectRaw('COALESCE(SUM(bytes_up), 0) AS bytes_up, COALESCE(SUM(bytes_down), 0) AS bytes_down, COUNT(*) AS event_count')
            ->first();

        $up = (int) $row->bytes_up;
        $down = (int) $row->bytes_down;

        return ['bytes_up' => $up, 'bytes_down' => $down, 'bytes_total' => $up + $down, 'event_count' => (int) $row->event_count];
    }
}
