<?php

namespace App\Console\Commands;

use App\Services\GovUsageService;
use Illuminate\Console\Command;

class GovUsage extends Command
{
    protected $signature = 'suzu:gov-usage {user_id?} {--overrides : List governance speed overrides (internal readback)}';

    protected $description = 'Read a user’s rolling 24-hour governance usage';

    public function handle(GovUsageService $usage): int
    {
        if ($this->option('overrides')) {
            if (!\Illuminate\Support\Facades\Schema::hasTable('suzu_gov_speed_overrides')) {
                $this->error('Governance enforcement migration is pending.');
                return self::FAILURE;
            }
            $rows = \Illuminate\Support\Facades\DB::table('suzu_gov_speed_overrides')
                ->orderBy('user_id')
                ->get(['user_id', 'status', 'limit_bps', 'started_at', 'expires_at', 'released_at', 'evaluated_at', 'observed_24h_bytes', 'generation', 'rule_version']);
            $this->info(json_encode($rows, JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        }
        $userId = filter_var($this->argument('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($userId === false) {
            $this->error('user_id must be a positive integer.');
            return self::FAILURE;
        }

        $this->info(json_encode($usage->rolling24Hours($userId), JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
