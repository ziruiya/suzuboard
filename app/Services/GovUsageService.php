<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class GovUsageService
{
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
}
