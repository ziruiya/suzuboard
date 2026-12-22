<?php

namespace Tests\Unit\Services;

use App\Services\SubscribeUpdateIntervalService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SubscribeUpdateIntervalServiceTest extends TestCase
{
    public static function normalizeCases(): array
    {
        return [
            'int in range' => [6, 6],
            'lower bound' => [1, 1],
            'upper bound' => [72, 72],
            'numeric string' => ['12', 12],
            'padded numeric string' => [' 8 ', 8],
            'whole float' => [6.0, 6],
            'zero' => [0, null],
            'above max' => [73, null],
            'negative' => [-5, null],
            'negative string' => ['-5', null],
            'non-numeric string' => ['abc', null],
            'decimal string' => ['6.5', null],
            'decimal float' => [6.5, null],
            'null' => [null, null],
            'bool' => [true, null],
            'array' => [[6], null],
            'empty string' => ['', null],
        ];
    }

    #[DataProvider('normalizeCases')]
    public function test_normalize(mixed $input, ?int $expected): void
    {
        $this->assertSame($expected, SubscribeUpdateIntervalService::normalize($input));
    }

    public function test_spec_is_pinned_by_behaviour_not_constant_mirror(): void
    {
        // DB-06: the frozen spec (key 'subscribe_update_interval_hours',
        // default 6h, range 1..72h) is pinned through observable behaviour
        // against literal bounds, so changing a constant without the
        // behaviour (or vice versa) fails here.
        $this->assertSame('subscribe_update_interval_hours', SubscribeUpdateIntervalService::SETTING_KEY);
        // Range edges as literals (independent of MIN/MAX constants):
        $this->assertSame(1, SubscribeUpdateIntervalService::normalize(1));
        $this->assertSame(72, SubscribeUpdateIntervalService::normalize(72));
        $this->assertNull(SubscribeUpdateIntervalService::normalize(0));
        $this->assertNull(SubscribeUpdateIntervalService::normalize(73));
        // The constants must agree with those literal behavioural bounds:
        $this->assertSame(1, SubscribeUpdateIntervalService::MIN_HOURS);
        $this->assertSame(72, SubscribeUpdateIntervalService::MAX_HOURS);
        $this->assertSame(6, SubscribeUpdateIntervalService::DEFAULT_HOURS);
        // And the default must itself be a valid (normalizable) value:
        $this->assertSame(6, SubscribeUpdateIntervalService::normalize(SubscribeUpdateIntervalService::DEFAULT_HOURS));
    }
}
