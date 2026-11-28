<?php

namespace App\Console\Commands;

use App\Services\GovUsageService;
use Illuminate\Console\Command;

class GovUsage extends Command
{
    protected $signature = 'suzu:gov-usage {user_id}';

    protected $description = 'Read a user’s rolling 24-hour governance usage';

    public function handle(GovUsageService $usage): int
    {
        $userId = filter_var($this->argument('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($userId === false) {
            $this->error('user_id must be a positive integer.');
            return self::FAILURE;
        }

        $this->info(json_encode($usage->rolling24Hours($userId), JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
