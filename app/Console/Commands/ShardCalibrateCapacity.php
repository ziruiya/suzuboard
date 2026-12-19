<?php

namespace App\Console\Commands;

use App\Services\Shard\ShardCapacityCalibrator;
use Illuminate\Console\Command;

/**
 * shard:calibrate-capacity — the F27 calibration procedure as an
 * operator tool (design 2.1: the calibrated capacity is the
 * pre-activation gate for a serving group).
 *
 * Default mode is report-only: it prints the live basis (machines,
 * occupancy, 7-day traffic cross-check), the formula and the
 * recommended value. --apply writes through the coordination entry;
 * an explicit --value overrides the recommendation (the basis is
 * still printed, so the window record shows what was overridden).
 * Applying below current occupancy needs --force (it freezes new
 * allocation for the group by design).
 */
class ShardCalibrateCapacity extends Command
{
    protected $signature = 'shard:calibrate-capacity
        {shard : v2_server_shard id}
        {--value= : Explicit capacity instead of the formula recommendation}
        {--apply : Write the value (default: report only)}
        {--force : Allow applying a value below current occupancy}
        {--actor= : Operator identity recorded with the write}';

    protected $description = 'Shard B5: F27 capacity calibration report / apply for one shard';

    public function handle(ShardCapacityCalibrator $calibrator): int
    {
        $shardId = (int) $this->argument('shard');
        $actor = (string) ($this->option('actor') ?: 'console');
        $value = $this->option('value') !== null ? (int) $this->option('value') : null;

        try {
            if ($this->option('apply')) {
                $basis = $calibrator->apply($shardId, $value, $actor, (bool) $this->option('force'));
            } else {
                $basis = $calibrator->recommend($shardId);
                $basis['applied_capacity'] = null;
            }
        } catch (\Throwable $e) {
            $this->error('REFUSED: ' . $e->getMessage());
            return self::FAILURE;
        }

        foreach (['shard', 'shard_status', 'current_capacity', 'machines', 'machine_ids',
                  'machines_carrying_enterprise', 'enabled_lines', 'effective_paid', 'occupancy',
                  'formula', 'recommended_capacity', 'applied_capacity'] as $k) {
            $v = $basis[$k] ?? null;
            $this->info(sprintf('  %-28s %s', $k, is_array($v) ? json_encode($v) : var_export($v, true)));
        }
        if (is_array($basis['traffic_7d'] ?? null)) {
            $this->info('  traffic_7d                   ' . json_encode($basis['traffic_7d']));
        }
        if (($basis['applied_capacity'] ?? null) !== null) {
            $this->info('APPLIED capacity=' . $basis['applied_capacity']
                . ' by ' . $actor
                . (!empty($basis['forced_below_occupancy']) ? ' (FORCED below occupancy)' : ''));
        } else {
            $this->info('report only (no --apply): nothing written');
        }
        return self::SUCCESS;
    }
}
