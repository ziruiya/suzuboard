<?php

namespace App\Services\Payment;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\Payment\PaymentReleaseState as State;

final class PaymentReleaseStateService
{
    public const KEY = 'payment_verification_release_state';

    // Bypass the request/Redis snapshot in long-running workers.
    public function current(bool $lock = false): State
    {
        $query = Setting::where('name', self::KEY);
        $row = ($lock ? $query->sharedLock() : $query)->first();
        if (!$row) {
            // R2-P3-070 (F-P-26-15): a missing release-state row used
            // to fall back to OBSERVATION (the most permissive
            // recording state) silently. Keep the fallback — callers
            // depend on a State — but make the lost ledger visible.
            Log::warning('payment.release_state.missing_row_defaulted', ['key' => self::KEY]);
            return State::OBSERVATION;
        }
        $state = State::tryFrom((string) $row->value);
        if ($state === null) {
            // A corrupted / out-of-enum value used to throw a
            // ValueError (an \Error) straight through applyPayment()'s
            // \Exception handling and 500 every payment path. Fail
            // closed on PAUSED_SAFE instead and alert.
            Log::error('payment.release_state.invalid_value', ['key' => self::KEY, 'value' => $row->value]);
            app(PaymentSecurityAlertService::class)->send('high',
                'Payment release state value is invalid; failing closed as PAUSED_SAFE');
            return State::PAUSED_SAFE;
        }
        return $state;
    }

    public function transitionTo(State $next): void
    {
        $message = DB::transaction(function () use ($next) {
            $row = Setting::where('name', self::KEY)->lockForUpdate()->first();
            // Same invalid-value tolerance as current(): an
            // out-of-enum stored value counts as PAUSED_SAFE (the
            // fail-closed state), never as a ValueError.
            $from = $row ? (State::tryFrom((string) $row->value) ?? State::PAUSED_SAFE) : State::OBSERVATION;
            $legal = match ($next) {
                State::PREPARED => $from === State::OBSERVATION,
                State::ENFORCED => in_array($from, [State::PREPARED, State::PAUSED_SAFE], true),
                State::PAUSED_SAFE => true,
                default => false,
            };
            if (!$legal) {
                throw new \DomainException('Illegal payment release transition');
            }
            if ($next === State::PREPARED) {
                $age = time() - (int) Setting::where('name', 'payment_poll_last_success_at')->value('value');
                if ($age < 0 || $age > 900) {
                    throw new \DomainException('Run payment:poll-pending successfully within 15 minutes first');
                }
            }
            admin_setting([self::KEY => $next->value]);
            PaymentEvents::append(null, PaymentSource::RECONCILIATION, null, [
                'kind' => 'transition', 'from' => $from->value, 'to' => $next->value,
            ]);
            return "Payment release {$from->value} -> {$next->value}";
        }, 3);
        Log::info($message);
        app(PaymentSecurityAlertService::class)->send('medium', $message);
    }
}
