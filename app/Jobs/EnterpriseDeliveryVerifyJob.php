<?php

namespace App\Jobs;

use App\Models\EnterpriseInventoryAlert;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryLog;
use App\Models\EnterpriseOrderIntent;
use App\Services\Enterprise\EnterpriseInventoryHealthService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Post-assignment delivery verification, dispatched after the paid()/open()
 * transaction commits: renders the subscription through the probe identity
 * and probes both kit nodes end to end. Success moves the intent to
 * DELIVERED; failure raises an ops alert (the customer keeps the lines —
 * verification failure is an ops problem, not a reason to roll back a
 * completed order).
 *
 * Verification is retried with increasing backoff over a bounded window:
 * right after assignment the agent may not have synced the kit's nodes
 * yet, and a single immediate probe misjudges that lag as a delivery
 * failure. Only when every attempt in the window has failed is the
 * delivery declared failed (fail-closed semantics unchanged).
 *
 * SB-ER-008: each queue execution performs exactly ONE bounded probe.
 * The previous shape slept through the whole backoff ladder (210s)
 * inside a single execution, but the production Horizon workers time
 * out at 30s — the process was killed mid-ladder, the retry restarted
 * the ladder from attempt 1, and the terminal alert could never fire.
 * Attempts now advance by re-dispatching the next attempt as a fresh
 * job with the ladder delay, so every execution fits the worker
 * timeout and the final attempt reliably raises the persistent alert.
 */
class EnterpriseDeliveryVerifyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // F-P-12-08: queue-level retry contract. Previously the job declared
    // no $tries/$timeout/$backoff, so an exception thrown by the probe
    // stage (network/service failure inside verifyDelivery) failed the
    // job on the queue's single default attempt: neither the
    // re-dispatch chain below nor the terminal alert could ever run,
    // and the intent stayed silently RESERVED. A queue retry re-runs
    // the SAME chain attempt (the attempt counter lives in the job
    // payload), so it composes with - never replaces - the chain.
    public int $tries = 3;
    public int $timeout = 30;
    public array $backoff = [10, 30];

    public function __construct(
        public int $kitId,
        public int $intentId,
        public int $attempt = 1,
        public int $deferrals = 0,
        public ?int $deferDeadline = null,
    ) {
    }

    public function handle(EnterpriseInventoryHealthService $health): void
    {
        $kit = EnterpriseInventoryKit::find($this->kitId);
        $intent = EnterpriseOrderIntent::find($this->intentId);
        if (!$kit || !$intent) {
            return;
        }
        // R4-M02 idempotency: only a still-RESERVED intent has delivery
        // work outstanding. A late or duplicated job that arrives after
        // the intent reached DELIVERED (or any other terminal state)
        // must be a no-op — it may neither re-probe, re-dispatch a
        // retry chain, nor raise a failure alert for a delivery that
        // already succeeded.
        if ($intent->status !== EnterpriseOrderIntent::STATUS_RESERVED) {
            return;
        }
        $backoff = array_map('intval', (array) config('suzu_enterprise.delivery_verify_backoff_seconds', [20, 40, 60, 90]));
        $maxAttempts = count($backoff) + 1;

        $result = $health->verifyDelivery($kit);

        // R4-M02-R1 (GPT residual ruling): the entry gate above is not
        // enough — a concurrent job may commit DELIVERED while THIS
        // job is still probing, and the stale in-memory intent would
        // then raise alerts or spawn retry chains for a finished
        // delivery. Every outcome commit (DELIVERED write, failure
        // alert, deferral-exhaustion alert) and every chain dispatch
        // therefore passes through ONE locked re-verification: the
        // intent row is re-read with lockForUpdate inside a
        // transaction, and the outcome is applied only if the intent
        // is still RESERVED and still bound to this kit. Dispatches
        // are executed after the transaction commits. Alert raising
        // is additionally idempotent at the model layer
        // (EnterpriseInventoryAlert::raise keeps one OPEN alert per
        // kit+type), so duplicate exhaustion paths cannot stack
        // duplicate live alerts.
        $dispatch = null;
        DB::transaction(function () use ($kit, $result, $backoff, $maxAttempts, &$dispatch) {
            $intent = EnterpriseOrderIntent::lockForUpdate()->find($this->intentId);
            if (!$intent
                || $intent->status !== EnterpriseOrderIntent::STATUS_RESERVED
                || (int) $intent->kit_id !== (int) $this->kitId) {
                return;
            }

            if (($result['ok'] ?? false) === true) {
                $intent->status = EnterpriseOrderIntent::STATUS_DELIVERED;
                $intent->save();
                return;
            }

            if (($result['deferred'] ?? false) === true) {
                // ENT-PROBE-01: probe-identity lock contention is an
                // infrastructure deferral, not a delivery failure —
                // the probe never ran. Re-queue the SAME attempt after
                // a delay: the failure budget is not consumed and the
                // exhaustion alert can never fire on contention alone.
                //
                // R4-M02 (GPT diff-review ruling): the deferral chain
                // must still have an endpoint independent of the
                // health-failure budget. Deferrals are counted in the
                // job payload and bounded by BOTH a maximum count and
                // a wall-clock deadline (anchored at the first
                // deferral). On exhaustion the chain stops and raises
                // a dedicated ops alert — the delivery is NOT declared
                // health-failed and the intent stays RESERVED for
                // manual handling, but a customer delivery can no
                // longer wait silently forever.
                $maxDeferrals = (int) config('suzu_enterprise.delivery_verify_max_deferrals', 20);
                $deadlineSeconds = (int) config('suzu_enterprise.delivery_verify_defer_deadline_seconds', 3600);
                $deadline = $this->deferDeadline ?? (time() + $deadlineSeconds);
                $deferrals = $this->deferrals + 1;
                if ($deferrals > $maxDeferrals || time() > $deadline) {
                    EnterpriseInventoryLog::record(
                        $kit->id,
                        'delivery.verify.deferred_exhausted',
                        "delivery verification for intent #{$intent->id} deferred {$deferrals} times without the probe ever running (max {$maxDeferrals}, deadline {$deadlineSeconds}s); alerting ops, intent left RESERVED"
                    );
                    EnterpriseInventoryAlert::raise(
                        $kit->purpose_id,
                        $kit->id,
                        EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_DEFERRED,
                        "Delivery verification for kit #{$kit->id} (order intent #{$intent->id}) could not run: probe lock contention persisted beyond the deferral budget"
                    );
                    return;
                }
                $dispatch = [$this->attempt, $deferrals, $deadline, (int) ($backoff[$this->attempt - 1] ?? 60)];
                return;
            }

            if ($this->attempt < $maxAttempts) {
                // R4-M02-R2 (GPT residual ruling): the deferral
                // deadline binds EVERY continuation dispatch, not
                // only the deferred path. If contention earlier in
                // this chain anchored a deadline and it has now
                // passed, a real failure result must not advance the
                // chain either — the chain ends with the deferral
                // timeout alert (never a fabricated health failure).
                // A successful result is unaffected and may still
                // complete the delivery above.
                if ($this->deferDeadline !== null && time() > $this->deferDeadline) {
                    EnterpriseInventoryLog::record(
                        $kit->id,
                        'delivery.verify.deferred_exhausted',
                        "delivery verification for intent #{$intent->id} reached its deferral deadline ({$this->deferDeadline}) with a failing probe at attempt {$this->attempt}; chain stopped, alerting ops as deferral timeout, intent left RESERVED"
                    );
                    EnterpriseInventoryAlert::raise(
                        $kit->purpose_id,
                        $kit->id,
                        EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_DEFERRED,
                        "Delivery verification for kit #{$kit->id} (order intent #{$intent->id}) exceeded the deferral deadline after probe-lock contention earlier in the chain"
                    );
                    return;
                }
                $delay = (int) ($backoff[$this->attempt - 1] ?? 0);
                EnterpriseInventoryLog::record(
                    $kit->id,
                    'delivery.verify.retry',
                    "delivery verification attempt {$this->attempt}/{$maxAttempts} failed; retrying in {$delay}s (agent sync may lag)"
                );
                // R4-M02-R1: the deferral budget is carried across the
                // attempt advance — it is a property of the whole
                // delivery chain, never reset per attempt. Total chain
                // wait is therefore bounded by the failure ladder
                // (maxAttempts probes + backoff sum) for real failures
                // and by maxDeferrals + deferDeadline for contention,
                // whichever path the chain takes.
                $dispatch = [$this->attempt + 1, $this->deferrals, $this->deferDeadline, $delay];
                return;
            }

            EnterpriseInventoryAlert::raise(
                $kit->purpose_id,
                $kit->id,
                EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_FAILED,
                "Delivery verification failed for kit #{$kit->id} (order intent #{$intent->id})"
            );
        });

        if ($dispatch !== null) {
            [$nextAttempt, $nextDeferrals, $nextDeadline, $nextDelay] = $dispatch;
            self::dispatch($this->kitId, $this->intentId, $nextAttempt, $nextDeferrals, $nextDeadline)->delay($nextDelay);
        }
    }

    /**
     * F-P-12-08: terminal queue failure (all $tries exhausted, e.g. the
     * probe stage kept throwing). The class header promises the final
     * attempt reliably raises the persistent alert; without failed()
     * that promise was false for the exception path. The alert is
     * raised only when the intent is still RESERVED for this kit -
     * a delivery that completed in the meantime must not be flagged -
     * and raise() itself is idempotent per (kit, type). This method
     * must never throw: it runs in the queue failure path.
     */
    public function failed(?\Throwable $exception = null): void
    {
        try {
            $kit = EnterpriseInventoryKit::find($this->kitId);
            $intent = EnterpriseOrderIntent::find($this->intentId);
            if (!$kit || !$intent
                || $intent->status !== EnterpriseOrderIntent::STATUS_RESERVED
                || (int) $intent->kit_id !== (int) $this->kitId) {
                return;
            }
            EnterpriseInventoryLog::record(
                $kit->id,
                'delivery.verify.job_failed',
                "delivery verification job for intent #{$intent->id} failed terminally at attempt {$this->attempt}: " . ($exception?->getMessage() ?? 'unknown error')
            );
            EnterpriseInventoryAlert::raise(
                $kit->purpose_id,
                $kit->id,
                EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_FAILED,
                "Delivery verification failed for kit #{$kit->id} (order intent #{$intent->id}): verification job exhausted its retries"
            );
        } catch (\Throwable) {
            // Never mask the original queue failure.
        }
    }
}
