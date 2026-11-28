<?php

namespace App\Console\Commands;

use App\Services\GovUsageProjector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class GovProject extends Command
{
    protected $signature = 'suzu:gov-project {--rebuild : Rebuild usage events from retained applied accounting results}';

    protected $description = 'Project completed traffic accounting into governance usage events';

    public function handle(GovUsageProjector $projector): int
    {
        if (!Schema::hasTable('suzu_gov_projection_state')) {
            $this->error('Governance usage migration is pending.');
            return self::FAILURE;
        }

        $this->info(json_encode($projector->run(now()->timestamp, $this->option('rebuild')), JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
