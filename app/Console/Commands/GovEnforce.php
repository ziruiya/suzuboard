<?php

namespace App\Console\Commands;

use App\Services\GovSpeedEnforcementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class GovEnforce extends Command
{
    protected $signature = 'suzu:gov-enforce';

    protected $description = 'Evaluate SB-GOV automatic speed-limit governance (state machine over G0 usage truth)';

    public function handle(GovSpeedEnforcementService $enforcement): int
    {
        if (!Schema::hasTable('suzu_gov_speed_overrides')) {
            $this->error('Governance enforcement migration is pending.');
            return self::FAILURE;
        }
        if (!config('gov.enforcement_enabled')) {
            $this->info('{"status":"disabled"}');
            return self::SUCCESS;
        }

        $this->info(json_encode($enforcement->evaluate(), JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
