<?php

namespace App\Console\Commands;

use App\Services\Payment\{PaymentReleaseState, PaymentReleaseStateService};
use Illuminate\Console\Command;

class PaymentRelease extends Command
{
    protected $signature = 'payment:release-state {state?}';
    protected $description = '查询或迁移支付核验发布状态';

    public function handle(PaymentReleaseStateService $service): int
    {
        try {
            if ($this->argument('state') !== null) {
                $service->transitionTo(PaymentReleaseState::from($this->argument('state')));
            }
            $this->line($service->current()->value);
            return self::SUCCESS;
        } catch (\DomainException|\ValueError $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }
}
