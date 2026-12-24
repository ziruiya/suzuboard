<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\OrderPaymentAttempt;
use App\Models\OrderReceipt;

final class PaymentQueue
{
    // R2-P3-070 (F-P-26-14): table names come from the models that
    // own them, not from string literals scattered in queries — a
    // model/table rename now propagates here instead of silently
    // querying the old name. ('v2_order' below is likewise sourced
    // from the Order model.)
    private static function orderTable(): string
    {
        return (new Order)->getTable();
    }

    public static function attempted()
    {
        return Order::whereExists(fn ($q) => $q->selectRaw('1')->from((new OrderPaymentAttempt)->getTable())
            ->whereColumn('order_id', self::orderTable() . '.id'));
    }

    public static function cancelled()
    {
        return self::attempted()->where('status', Order::STATUS_CANCELLED)
            ->where('updated_at', '>=', time() - 7 * 86400)
            ->whereNull('callback_no')
            ->whereNotExists(fn ($q) => $q->from(PaymentEvents::BINDINGS)->whereColumn('order_id', self::orderTable() . '.id'))
            ->whereNotExists(fn ($q) => $q->from((new OrderReceipt)->getTable())->whereColumn('order_id', self::orderTable() . '.id'))
            ->whereNotExists(fn ($q) => $q->from(PaymentEvents::TABLE)->whereColumn('order_id', self::orderTable() . '.id')
                ->where('source', 'reconciliation')->whereIn('verdict', ['REJECTED_UNPAID', 'REJECTED_NOT_FOUND']));
    }

    public static function backlog(): int
    {
        // Count orders once. A later definitive query supersedes pending evidence.
        return self::unresolved()->count();
    }

    public static function unresolved()
    {
        return self::attempted()->where(function ($q) {
            $q->where('status', Order::STATUS_PENDING)
                ->orWhereExists(fn ($e) => $e->from(PaymentEvents::TABLE . ' as e')
                    ->whereColumn('e.order_id', self::orderTable() . '.id')
                    ->where(function ($pending) {
                        $pending->where(fn ($p) => $p->where('e.verdict', 'UNVERIFIED_PENDING')
                            ->whereNotExists(fn ($later) => $later->from(PaymentEvents::TABLE . ' as newer')
                                ->whereColumn('newer.order_id', 'e.order_id')->whereColumn('newer.id', '>', 'e.id')))
                            ->orWhere(fn ($paid) => $paid->whereIn('e.verdict', ['VERIFIED', 'VERIFIED_FALLBACK_ATTEMPT'])
                                ->where(fn ($q) => $q->whereNull(self::orderTable() . '.callback_no')
                                    ->orWhereColumn(self::orderTable() . '.callback_no', '<>', 'e.upstream_trade_no'))
                                ->whereNotExists(fn ($b) => $b->from(PaymentEvents::BINDINGS)
                                    ->whereColumn('order_id', 'e.order_id')->whereColumn('upstream_trade_no', 'e.upstream_trade_no'))
                                ->whereNotExists(fn ($r) => $r->from((new OrderReceipt)->getTable())
                                    ->whereColumn('order_id', 'e.order_id')->whereColumn('callback_no', 'e.upstream_trade_no')));
                    }));
        });
    }
}
