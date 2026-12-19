<?php

namespace App\Console\Commands;

use App\Jobs\PollPaymentVerificationJob;
use App\Models\Order;
use App\Services\Payment\{PaymentQueue, PaymentSecurityAlertService, PaymentSource};
use Illuminate\Console\Command;

class PollPendingPayments extends Command
{
    protected $signature = 'payment:poll-pending';
    protected $description = '查单补偿与取消订单迟到付款核查';

    public function handle(): int
    {
        $now = time();
        $seen = [];
        $pending = PaymentQueue::attempted()->where('status', Order::STATUS_PENDING)
            ->whereBetween('created_at', [$now - 7200, $now - 181]);
        foreach ($pending->lazyById(200) as $order) {
            $seen[$order->id] = true;
            PollPaymentVerificationJob::dispatch($order->id);
        }
        foreach (PaymentQueue::cancelled()->lazyById(200) as $order) {
            if (!isset($seen[$order->id])) {
                PollPaymentVerificationJob::dispatch($order->id, PaymentSource::RECONCILIATION);
            }
        }
        $count = PaymentQueue::backlog();
        if ($count >= 20) {
            app(PaymentSecurityAlertService::class)->send('high', "Payment backlog=$count");
        }
        admin_setting(['payment_poll_last_success_at' => time()]);
        return self::SUCCESS;
    }
}
