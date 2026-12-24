<?php

namespace App\Console\Commands;

use App\Jobs\OrderHandleJob;
use Illuminate\Console\Command;
use App\Models\Order;
use Illuminate\Support\Facades\Cache;

class CheckOrder extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:order';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '订单检查任务';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        Order::whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
            ->orderBy('created_at', 'ASC')
            ->lazyById(200)
            ->each(function ($order) {
                // Dedup marker: overlapping scheduler runs must not
                // dispatch the same order twice inside the window.
                if (Cache::add('check-order:dispatched:' . $order->trade_no, 1, 600)) {
                    OrderHandleJob::dispatch($order->trade_no);
                }
            });
    }
}
