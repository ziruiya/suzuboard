<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\Payment\{PaymentEvents, PaymentQueue};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonImmutable;

class PaymentMonthlyReport extends Command
{
    protected $signature = 'payment:monthly-report {YYYY-MM}';
    protected $description = '按付款月份列出完成订单及人工补单记录';

    public function handle(): int
    {
        $month = $this->argument('YYYY-MM');
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month)) {
            return self::FAILURE;
        }
        $start = CarbonImmutable::parse("$month-01")->startOfDay();
        $totals = array_fill_keys(['VERIFIED', 'VERIFIED_FALLBACK_ATTEMPT', 'MANUAL_PAID', 'E3', 'UNKNOWN'], 0);
        $orders = DB::table('v2_order as o')
            ->leftJoin(PaymentEvents::BINDINGS . ' as b', 'b.order_id', '=', 'o.id')
            ->leftJoin(PaymentEvents::TABLE . ' as e', function ($join) {
                $join->on('e.order_id', '=', 'o.id')->where(fn ($q) => $q
                    ->whereColumn('e.verification_id', 'b.verification_id')->orWhere('e.verdict', 'MANUAL_PAID'));
            })->where('o.status', Order::STATUS_COMPLETED)
            ->whereBetween('o.paid_at', [$start->timestamp, $start->addMonth()->timestamp - 1])
            ->select('o.trade_no', 'o.callback_no', 'e.verdict', 'e.detail')->orderBy('o.id');
        foreach ($orders->cursor() as $order) {
            $source = $order->verdict ?? ($order->callback_no === $order->trade_no ? 'E3' : 'UNKNOWN');
            $totals[$source]++;
            if ($source === 'MANUAL_PAID') {
                $detail = json_decode($order->detail, true);
                $this->output->writeln(json_encode([$order->trade_no, $detail['note'], $detail['admin_id']],
                    JSON_UNESCAPED_UNICODE), \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
            }
        }
        $this->line(implode(',', array_keys($totals)));
        $this->line(implode(',', $totals));
        $this->line('Current backlog=' . PaymentQueue::backlog());
        return self::SUCCESS;
    }
}
