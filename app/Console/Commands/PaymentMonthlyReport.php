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
            $source = $order->verdict;
            if ($source === null) {
                // F-P-02-12: E3 means "callback number equals trade
                // number"; two NULLs are the absence of evidence, not
                // an equality, and must not be classified as E3.
                $source = ($order->callback_no !== null && $order->trade_no !== null
                    && $order->callback_no === $order->trade_no) ? 'E3' : 'UNKNOWN';
            }
            // F-P-02-11: a verdict outside the five known buckets folds
            // into UNKNOWN so the header/count rows can never drift
            // out of alignment via a dynamically added key.
            if (!array_key_exists($source, $totals)) {
                $source = 'UNKNOWN';
            }
            $totals[$source]++;
            if ($source === 'MANUAL_PAID') {
                // F-P-02-13: detail may be NULL or lack the keys; emit
                // empty fields instead of array-access warnings.
                $detail = json_decode((string) $order->detail, true);
                $note = is_array($detail) ? ($detail['note'] ?? '') : '';
                $adminId = is_array($detail) ? ($detail['admin_id'] ?? '') : '';
                $this->output->writeln(json_encode([$order->trade_no, $note, $adminId],
                    JSON_UNESCAPED_UNICODE), \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
            }
        }
        $this->line(implode(',', array_keys($totals)));
        $this->line(implode(',', $totals));
        $this->line('Current backlog=' . PaymentQueue::backlog());
        return self::SUCCESS;
    }
}
