<?php

namespace App\Contracts;

interface PaymentInterface
{
    public function supportsIndependentVerification(): bool;
    public function queryOrder(string $outTradeNo): ?array;
    public function queryOrderByTradeNo(string $tradeNo): ?array;
    public function form(): array;
    public function pay($order): array;
    public function notify($params);
}
