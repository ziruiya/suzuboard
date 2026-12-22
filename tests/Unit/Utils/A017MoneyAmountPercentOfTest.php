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
     * DB-06 golden table (R2-P2-C): expected values are frozen literals,
     * hand-checked for the integer path (floor(amount * percent / 100)) and
     * frozen once for the float-path rows. The pre-A01-7 baseline replica
     * that used to generate expectations in-test was removed: it mirrored
     * the implementation formula, so a formula error passed both sides.
     * Rows are keyed by amount; columns follow $percents order in the test.
     */
    private static function goldenMatrix(): array
    {
        return [
            1 => [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 1, 1],
            33 => [0, 0, 0, 4, 4, 10, 16, 16, 32, 32, 32, 32, 33, 33, 33, 33],
            99 => [0, 0, 0, 12, 12, 32, 49, 49, 98, 98, 98, 98, 99, 99, 99, 99],
            100 => [1, 1, 1, 12, 12, 33, 50, 50, 99, 99, 99, 99, 100, 100, 100, 100],
            1999 => [19, 19, 19, 249, 249, 659, 999, 999, 1979, 1979, 1979, 1989, 1999, 1999, 1999, 1999],
            1234567 => [12345, 12345, 12345, 154320, 154320, 407407, 617283, 617283, 1222221, 1222221, 1222221, 1228394, 1234567, 1234567, 1234567, 1234567],
            92233720368547758 => [922337203685477, 922337203685477, 922337203685477, 11529215046068470, 11529215046068470, 30437127721620760, 46116860184273879, 46116860184273880, 91311383164862280, 91311383164862280, 91311383164862272, 91772551766705024, 92233720368547758, 92233720368547758, 92233720368547760, 92233720368547760],
            92233720368547759 => [922337203685477, 922337203685477, 922337203685477, 11529215046068470, 11529215046068470, 30437127721620760, 46116860184273879, 46116860184273880, 91311383164862281, 91311383164862281, 91311383164862272, 91772551766705024, 92233720368547760, 92233720368547760, 92233720368547760, 92233720368547760],
            184467440737095616 => [1844674407370956, 1844674407370956, 1844674407370956, 23058430092136948, 23058430092136948, 60874255443241553, 92233720368547792, 92233720368547792, 182622766329724672, 182622766329724672, 182622766329724672, 183545103533410144, 184467440737095584, 184467440737095584, 184467440737095584, 184467440737095584],
        ];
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

    public function test_legal_values_up_to_100_match_golden_across_integer_and_float_paths(): void
    {
        $percents = [
            1, '1', 1.0, 12.5, '12.5', 33, 50, 50.0, 99, '99', 99.0, 99.5, 100, '100', 100.0, '100.0',
        ];

        foreach (self::goldenMatrix() as $amount => $expectedRow) {
            foreach ($percents as $i => $percent) {
                $this->assertSame(
                    $expectedRow[$i],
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
        // DB-06 golden: frozen 64-bit float-path value (guarded so 32-bit
        // platforms skip instead of failing on a platform-specific literal).
        if (PHP_INT_SIZE === 8) {
            $this->assertSame(9223372036854774784, MoneyAmount::percentOf(PHP_INT_MAX - 512, 100.0));
        }

        // Large exact integer-path inputs remain exact and do not spuriously reject.
        $maxExact100 = intdiv(PHP_INT_MAX, 100);
        $this->assertSame($maxExact100, MoneyAmount::percentOf($maxExact100, 100));

        $maxExact50 = intdiv(PHP_INT_MAX, 50);
        // Hand-derived golden: 184467440737095516 * 50 / 100 = 92233720368547758.
        $this->assertSame(92233720368547758, MoneyAmount::percentOf($maxExact50, 50));

        // Non-overflowing float path at PHP_INT_MAX: frozen golden literal
        // (was recomputed in-test with the implementation's own expression).
        if (PHP_INT_SIZE === 8) {
            $this->assertSame(9131138316486227968, MoneyAmount::percentOf(PHP_INT_MAX, 99));
        }
    }
}
