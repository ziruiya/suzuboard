<?php

namespace Tests\Support;

use App\Models\Order;
use App\Services\OrderService;

/**
 * DB-07 (round-2 full-code audit): the single sanctioned fixture for
 * marking an order paid in tests.
 *
 * Before this trait, at least six test files carried their own
 * near-verbatim purchaseAndPay() copies that fabricated a 'CB-'
 * callback number plus evidence computed from the order's own
 * total_amount/handling_amount and called OrderService::paid()
 * directly, discarding the return value. The copies drifted, failures
 * surfaced only indirectly, and nothing stated what the shortcut does
 * and does not prove.
 *
 * Scope, stated once and binding on every user of this trait:
 *  - The evidence built here is fabricated in-test. It is passed
 *    through OrderService::applyPayment()'s reconciliation gate
 *    (trade_no bound to the order, currency CNY, amount equal to
 *    total_amount + handling_amount or a recorded payment attempt's
 *    payable_cents) — the same checks production applies to evidence
 *    handed to paid(). assertEvidenceRejected() exists so suites can
 *    prove that gate actually rejects mismatches.
 *  - This fixture does NOT exercise the gateway callback entry:
 *    PaymentController::notify(), PaymentService signature
 *    verification, or VerifiedPaymentFact independent verification.
 *    Those layers need their own coverage at the gateway layer; no
 *    conclusion about forged-callback resistance may be drawn from
 *    tests that pay through this trait.
 *  - The 'CB-' callback number is a test-only identifier. It is never
 *    a production credential and must not be copied into non-test code.
 *  - paid()'s return value is always asserted here: a rejected
 *    payment must fail the test at the payment call, not indirectly
 *    through later state assertions.
 */
trait PaysOrderWithReconciledEvidence
{
    /**
     * Pay $order with evidence that reconciles against the order row
     * itself, asserting paid() accepts it. Returns the fresh order.
     */
    protected function payOrderWithReconciledEvidence(Order $order): Order
    {
        $this->assertTrue(
            (new OrderService($order))->paid('CB-' . $order->trade_no, $this->reconciledEvidenceFor($order)),
            'paid() must accept evidence that reconciles with the order'
        );
        return $order->fresh();
    }

    /** Evidence that OrderService::applyPayment() must reconcile. */
    protected function reconciledEvidenceFor(Order $order): array
    {
        return [
            'trade_no' => $order->trade_no,
            'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0),
            'paid_currency' => 'CNY',
        ];
    }

    /**
     * Assert the reconciliation gate rejects $evidence: paid() returns
     * false and the order stays PENDING (no paid_at, no callback_no).
     */
    protected function assertEvidenceRejected(Order $order, array $evidence): void
    {
        $this->assertFalse(
            (new OrderService($order))->paid('CB-' . $order->trade_no, $evidence),
            'paid() must reject evidence that does not reconcile with the order'
        );
        $fresh = $order->fresh();
        $this->assertSame(Order::STATUS_PENDING, (int) $fresh->status, 'rejected evidence must leave the order pending');
        $this->assertEmpty($fresh->paid_at, 'rejected evidence must not stamp paid_at');
    }
}
