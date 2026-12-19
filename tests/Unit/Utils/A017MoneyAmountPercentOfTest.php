<?php

namespace Tests\Unit\Utils;

use App\Utils\MoneyAmount;
use PHPUnit\Framework\TestCase;

/**
 * A01-7 (M16-002 / M16-003): matrix and boundary verification for MoneyAmount::percentOf().
 */
class A017MoneyAmountPercentOfTest extends TestCase
{
    /**
     * Exact pre-A01-7 baseline behavior for legal inputs ($percent <= 100)
     * that do not saturate at PHP_INT_MAX.
     */
    private static function baselinePercentOf(int $amountCents, $percent): int
    {
        if ($amountCents <= 0 || !is_numeric($percent)) {
            return 0;
        }
        $percent = $percent + 0;
        if ($percent <= 0) {
            return 0;
        }
        if (is_int($percent) && $amountCents <= intdiv(PHP_INT_MAX, $percent)) {
            return intdiv($amountCents * $percent, 100);
        }
        $result = floor($amountCents * ((float) $percent) / 100);
        if ($result >= (float) PHP_INT_MAX) {
            return PHP_INT_MAX;
        }
        return (int) $result;
    }

    public function test_non_numeric_negative_and_zero_percent_keep_legacy_zero_semantics(): void
    {
        $nonNumeric = ['abc', '', null, [], false, true, '12abc', NAN];
        foreach ($nonNumeric as $percent) {
            $this->assertSame(0, MoneyAmount::percentOf(10000, $percent));
            $this->assertSame(0, MoneyAmount::percentOf(0, $percent));
        }

        $nonPositive = [-100, -1, -0.01, '-50', 0, 0.0, '0', '0.0', -INF];
        foreach ($nonPositive as $percent) {
            $this->assertSame(0, MoneyAmount::percentOf(10000, $percent));
            $this->assertSame(0, MoneyAmount::percentOf(-500, $percent));
        }

        foreach ([0, 1, 50, 99, 100, 12.5] as $legalPercent) {
            $this->assertSame(0, MoneyAmount::percentOf(0, $legalPercent));
            $this->assertSame(0, MoneyAmount::percentOf(-1000, $legalPercent));
        }
    }

    public function test_percent_above_100_returns_null_without_clamping(): void
    {
        $outOfRange = [100.0001, 100.01, 101, '101', '100.5', 150, 200, 1000, PHP_INT_MAX, INF, '1e309'];
        foreach ($outOfRange as $percent) {
            $this->assertNull(
                MoneyAmount::percentOf(10000, $percent),
                'percentOf(10000, ' . var_export($percent, true) . ') must return null'
            );
            $this->assertNull(
                MoneyAmount::percentOf(0, $percent),
                'percentOf(0, ' . var_export($percent, true) . ') must reject illegal >100 percent as null'
            );
            $this->assertNull(
                MoneyAmount::percentOf(-100, $percent),
                'percentOf(-100, ' . var_export($percent, true) . ') must reject illegal >100 percent as null'
            );
        }
    }

    public function test_legal_values_up_to_100_match_baseline_across_integer_and_float_paths(): void
    {
        $amounts = [
            1,
            33,
            99,
            100,
            1999,
            1234567,
            intdiv(PHP_INT_MAX, 100), // largest exact 100% integer-path input
            intdiv(PHP_INT_MAX, 100) + 1, // crosses from int path into float path at 100%
            intdiv(PHP_INT_MAX, 50) + 100, // crosses into float path at 50% without overflowing PHP_INT_MAX
        ];

        $percents = [
            1,
            '1',
            1.0,
            12.5,
            '12.5',
            33,
            50,
            50.0,
            99,
            '99',
            99.0,
            99.5,
            100,
            '100',
            100.0,
            '100.0',
        ];

        foreach ($amounts as $amount) {
            foreach ($percents as $percent) {
                $expected = self::baselinePercentOf($amount, $percent);
                $this->assertSame(
                    $expected,
                    MoneyAmount::percentOf($amount, $percent),
                    "Mismatch for amount={$amount}, percent=" . var_export($percent, true)
                );
            }
        }
    }

    public function test_float_path_overflow_returns_null_instead_of_saturating_to_php_int_max(): void
    {
        $this->assertNull(MoneyAmount::percentOf(PHP_INT_MAX, 100));
        $this->assertNull(MoneyAmount::percentOf(PHP_INT_MAX, 100.0));
        $this->assertNull(MoneyAmount::percentOf(PHP_INT_MAX, '100'));
        $this->assertNull(MoneyAmount::percentOf(PHP_INT_MAX - 10, 100));
        $this->assertNull(MoneyAmount::percentOf(PHP_INT_MAX - 256, 100.0));
        $this->assertSame(9223372036854774784, MoneyAmount::percentOf(PHP_INT_MAX - 512, 100.0));

        // Large exact integer-path inputs remain exact and do not spuriously reject.
        $maxExact100 = intdiv(PHP_INT_MAX, 100);
        $this->assertSame($maxExact100, MoneyAmount::percentOf($maxExact100, 100));

        $maxExact50 = intdiv(PHP_INT_MAX, 50);
        $this->assertSame(intdiv($maxExact50 * 50, 100), MoneyAmount::percentOf($maxExact50, 50));

        // Non-overflowing float path at PHP_INT_MAX still returns exact floored int.
        $this->assertSame(
            (int) floor(PHP_INT_MAX * 99.0 / 100),
            MoneyAmount::percentOf(PHP_INT_MAX, 99)
        );
    }
}
