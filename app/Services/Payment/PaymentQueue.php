<?php

namespace App\Services\Payment;

use App\Models\Order;

final class PaymentQueue
{
    public static function attempted()
    {
        return Order::whereExists(fn ($q) => $q->selectRaw('1')->from('suzu_order_payment_attempts')
            ->whereColumn('order_id', 'v2_order.id'));
    }

    public static function cancelled()
    {
        return self::attempted()->where('status', Order::STATUS_CANCELLED)
            ->where('updated_at', '>=', time() - 7 * 86400)
            ->whereNull('callback_no')
            ->whereNotExists(fn ($q) => $q->from(PaymentEvents::BINDINGS)->whereColumn('order_id', 'v2_order.id'))
            ->whereNotExists(fn ($q) => $q->from('suzu_order_receipts')->whereColumn('order_id', 'v2_order.id'))
            ->whereNotExists(fn ($q) => $q->from(PaymentEvents::TABLE)->whereColumn('order_id', 'v2_order.id')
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
                    ->whereColumn('e.order_id', 'v2_order.id')
                    ->where(function ($pending) {
                        $pending->where(fn ($p) => $p->where('e.verdict', 'UNVERIFIED_PENDING')
                            ->whereNotExists(fn ($later) => $later->from(PaymentEvents::TABLE . ' as newer')
                                ->whereColumn('newer.order_id', 'e.order_id')->whereColumn('newer.id', '>', 'e.id')))
                            ->orWhere(fn ($paid) => $paid->whereIn('e.verdict', ['VERIFIED', 'VERIFIED_FALLBACK_ATTEMPT'])
                                ->where(fn ($q) => $q->whereNull('v2_order.callback_no')
                                    ->orWhereColumn('v2_order.callback_no', '<>', 'e.upstream_trade_no'))
                                ->whereNotExists(fn ($b) => $b->from(PaymentEvents::BINDINGS)
                                    ->whereColumn('order_id', 'e.order_id')->whereColumn('upstream_trade_no', 'e.upstream_trade_no'))
                                ->whereNotExists(fn ($r) => $r->from('suzu_order_receipts')
                                    ->whereColumn('order_id', 'e.order_id')->whereColumn('callback_no', 'e.upstream_trade_no')));
                    }));
        });
    }
}
