<?php

namespace App\Jobs;

use App\Services\OrderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * M13-M10-005 (D-1): async drain carrier for OrderService::open()
 * post-commit follow-up obligations.
 */
class DrainOrderOpenObligationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 30;

    public function __construct(
        public ?int $orderId = null,
    ) {
        $this->onQueue('order_handle');
    }

    public function handle(): void
    {
        if ($this->orderId !== null) {
            OrderService::drainOpenObligationsForOrder($this->orderId);
            return;
        }
        OrderService::drainPendingOpenObligations(respectBackoff: true);
    }
}
