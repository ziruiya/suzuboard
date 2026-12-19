<?php

namespace App\Services\Payment;

use App\Services\TelegramService;
use Illuminate\Support\Facades\Log;

class PaymentSecurityAlertService
{
    public function send(string $level, string $message): void
    {
        try {
            app(TelegramService::class)->sendMessageWithAdmin("[payment][$level] $message");
        } catch (\Throwable $e) {
            Log::error('Payment admin alert failed', ['level' => $level, 'exception' => $e::class]);
        }
    }
}
