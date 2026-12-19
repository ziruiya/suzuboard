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
        return $row ? State::from($row->value) : State::OBSERVATION;
    }

    public function transitionTo(State $next): void
    {
        $message = DB::transaction(function () use ($next) {
            $row = Setting::where('name', self::KEY)->lockForUpdate()->first();
            $from = $row ? State::from($row->value) : State::OBSERVATION;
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
