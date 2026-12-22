<?php

namespace App\Console\Commands;

use App\Services\Payment\{PaymentReleaseState, PaymentReleaseStateService};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PaymentRelease extends Command
{
    protected $signature = 'payment:release-state {state?} {--admin= : Operator id, required when transitioning state (audit trail)}';
    protected $description = '查询或迁移支付核验发布状态';

    public function handle(PaymentReleaseStateService $service): int
    {
        try {
            if ($this->argument('state') !== null) {
                // F-P-02-14: transitioning the payment-verification
                // release state is an operator action on the money path.
                // Require an explicit --admin=<id> (same rule as
                // pool:breaker-release: no default, so the audit trail
                // cannot be written under someone else's name) and log
                // the operator alongside the transition. Read-only
                // queries (no state argument) stay ungated.
                $admin = $this->option('admin');
                if ($admin === null || $admin === '' || (int) $admin <= 0) {
                    $this->error('payment:release-state requires an explicit --admin=<id> when transitioning state (no default).');
                    return self::FAILURE;
                }
                $from = $service->current();
                $service->transitionTo(PaymentReleaseState::from($this->argument('state')));
                Log::info("payment:release-state operator admin={$admin} {$from->value} -> {$service->current()->value}");
            }
            $this->line($service->current()->value);
            return self::SUCCESS;
        } catch (\DomainException|\ValueError $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }
}
