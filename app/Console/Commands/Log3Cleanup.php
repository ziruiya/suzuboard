<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class Log3Cleanup extends Command
{
    protected $signature = 'log3:cleanup';
    protected $description = 'Delete expired LOG-3 destination evidence slices';

    public function handle(): int
    {
        $now = CarbonImmutable::now('UTC');
        $deleted = 0;
        $slices = DB::table('log3_evidence_slices')
            ->where('expires_at', '<=', $now->toDateTimeString())
            ->orderBy('id')
            ->lazyById(200);

        foreach ($slices as $slice) {
            DB::transaction(function () use ($slice, $now, &$deleted) {
                $locked = DB::table('log3_evidence_slices')
                    ->where('id', $slice->id)
                    ->lockForUpdate()
                    ->first();
                if (!$locked || $locked->deleted_at !== null
                    || CarbonImmutable::parse((string) $locked->expires_at, 'UTC')->gt($now)) {
                    return;
                }

                DB::table('log3_evidence_rows')->where('slice_id', $locked->id)->delete();
                DB::table('log3_evidence_slices')->where('id', $locked->id)->delete();
                DB::table('log3_access_audit')->insert([
                    'actor_type' => 'system',
                    'actor_id' => 'log3:cleanup',
                    'action' => 'cleanup',
                    'target_type' => 'slice',
                    'target_id' => (string) $locked->id,
                    'scope' => json_encode(['expires_at' => $locked->expires_at], JSON_THROW_ON_ERROR),
                    'reason' => 'Automatic evidence expiry',
                    'created_at' => $now->toDateTimeString(),
                ]);
                $deleted++;
            });
        }

        Log::info('LOG3 patrol cleanup', [
            'event' => 'log3.evidence.cleanup',
            'deleted_slices' => $deleted,
            'cutoff_utc' => $now->format('Y-m-d\TH:i:s\Z'),
        ]);
        $this->info("log3 cleanup deleted_slices={$deleted}");

        return self::SUCCESS;
    }
}
