<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class OrderHandleJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    // R2-P3-056 (F-P-12-11): the upstream `protected $order` property was
    // removed — it was never read or written (handle() uses a local $order).
    protected $tradeNo;

    public $tries = 3;
    // R2-P3-056 (F-P-12-12): the timeout was 5s while OrderService::open()
    // runs a full fulfilment transaction; a worker killed mid-open left
    // the retry to re-enter open() against a half-finished first pass.
    // open() itself is re-entry safe (it re-locks the order row
    // lockForUpdate() under the STATUS_PROCESSING predicate inside its
    // transaction, so a second pass after the status moved on is a
    // no-op), and the timeout is raised to 30s so the normal path is not
    // killed mid-transaction in the first place.
    public $timeout = 30;
    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($tradeNo)
    {
        $this->onQueue('order_handle');
        $this->tradeNo = $tradeNo;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $order = Order::where('trade_no', $this->tradeNo)->first();
        if (!$order) return;
        $orderService = new OrderService($order);
        switch ($order->status) {
            // cancel
            case Order::STATUS_PENDING:
                if ($order->created_at <= (time() - 3600 * 2)) {
                    $orderService->cancel();
                }
                break;
            case Order::STATUS_PROCESSING:
                $orderService->open();
                break;
        }
    }
}
