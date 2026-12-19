<?php

namespace App\Services\Payment;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PaymentEvents
{
    public const TABLE = 'suzu_payment_verification_events';
    public const BINDINGS = 'suzu_payment_txn_bindings';

    public static function digest(array $raw): string
    {
        ksort($raw);
        return hash('sha256', json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    // Append only. MANUAL_PAID and NO_INDEPENDENT_VERIFICATION are event-only.
    public static function append(?int $orderId, PaymentSource $source, ?string $verdict, array $detail,
        array $fields = [], ?array $context = null): void
    {
        $now = time();
        DB::table(self::TABLE)->insert($fields + [
            'verification_id' => (string) Str::uuid(), 'order_id' => $orderId,
            'source' => $source->value, 'verdict' => $verdict,
            'raw_digest' => self::digest($context ?? $detail),
            'detail' => json_encode($detail, JSON_THROW_ON_ERROR),
            'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public static function record(VerifiedPaymentFact $fact, PaymentVerdict $verdict, array $detail): void
    {
        self::append($fact->order_id, $fact->source, $verdict->value, $detail + $fact->detail, [
            'verification_id' => $fact->verification_id, 'verified_at' => $fact->verified_at,
            'provider_id' => $fact->provider_id, 'attempt_id' => $fact->attempt_id,
            'merchant_id' => $fact->merchant_id, 'upstream_trade_no' => $fact->upstream_trade_no,
            'channel_type' => $fact->channel_type, 'amount_cents' => $fact->amount_cents,
            'currency_contract' => $fact->currency_contract, 'raw_digest' => $fact->raw_digest,
        ]);
    }
}
