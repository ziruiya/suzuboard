<?php

namespace Tests\Unit\Pool;

use App\Services\Pool\LabelGenerator;
use App\Services\Pool\PoolParams;
use PHPUnit\Framework\TestCase;

/**
 * Frozen-parameter guard: if a verdict value changes, this test must
 * be changed deliberately in the same commit as a new verdict.
 */
class PoolParamsAndGeneratorTest extends TestCase
{
    public function test_frozen_verdict_parameters(): void
    {
        $this->assertSame(3, PoolParams::DOMAINS_IN_USE);
        $this->assertSame(2, PoolParams::DOMAINS_HOT_SPARE);
        $this->assertSame(2, PoolParams::DOMAINS_COLD_SPARE);
        $this->assertSame(0.40, PoolParams::DOMAIN_USER_SHARE_CAP);
        $this->assertSame(12, PoolParams::LABEL_LENGTH);
        $this->assertSame('abcdefghijklmnopqrstuvwxyz234567', PoolParams::LABEL_ALPHABET);
        $this->assertSame(12, PoolParams::COHORT_MIN_MEMBERS);
        $this->assertSame(15, PoolParams::COHORT_MAX_MEMBERS);
        $this->assertSame(3, PoolParams::LABELS_PER_COHORT);
        $this->assertSame(18, PoolParams::RESERVE_PER_DOMAIN_MIN);
        $this->assertSame(0.30, PoolParams::RESERVE_ACTIVE_RATIO);
        $this->assertSame(108, PoolParams::POOL_RESERVE_TARGET);
        $this->assertSame(6, PoolParams::REPLENISH_TRIGGER_ABS);
        $this->assertSame(0.20, PoolParams::REPLENISH_TRIGGER_RATIO);
        $this->assertSame(2, PoolParams::SENTINEL_CONFIRM_ROUNDS);
        $this->assertSame(5, PoolParams::SLA_ISSUANCE_REJECT_MINUTES);
        $this->assertSame(15, PoolParams::SLA_LIST_REMOVAL_MINUTES);
        $this->assertSame(72, PoolParams::QUARANTINE_REVIEW_HOURS);
        $this->assertSame(3, PoolParams::BREAKER_DOMAIN_RETIRE_24H);
        $this->assertSame(60, PoolParams::BREAKER_CROSS_WINDOW_MINUTES);
        $this->assertSame(0.30, PoolParams::BREAKER_CROSS_DEAD_RATIO);
        $this->assertSame(2, PoolParams::BREAKER_DOMAIN_ANOMALY_COUNT);
        $this->assertSame(10, PoolParams::BREAKER_DOMAIN_ANOMALY_WINDOW_MINUTES);
        $this->assertSame(30, PoolParams::ROTATION_MAX_DAYS);
        $this->assertSame(5, PoolParams::ROTATION_JITTER_DAYS);
        $this->assertSame(72, PoolParams::MIN_SERVICE_HOURS);
    }

    public function test_reserve_target_and_trigger_math(): void
    {
        $this->assertSame(18, PoolParams::reserveTarget(0));
        $this->assertSame(18, PoolParams::reserveTarget(48));   // 30% = 14.4 -> floor 18 wins
        $this->assertSame(30, PoolParams::reserveTarget(100));  // 30% = 30
        $this->assertTrue(PoolParams::replenishmentTriggered(5, 100));
        $this->assertTrue(PoolParams::replenishmentTriggered(10, 100)); // < 20% of 100
        $this->assertFalse(PoolParams::replenishmentTriggered(20, 100));
        $this->assertFalse(PoolParams::replenishmentTriggered(6, 10));
    }

    public function test_label_generator_shape_and_uniqueness(): void
    {
        $generator = new LabelGenerator();
        $seen = [];
        for ($i = 0; $i < 2000; $i++) {
            $label = $generator->generate();
            $this->assertMatchesRegularExpression('/\A[a-z2-7]{12}\z/', $label);
            $seen[$label] = true;
        }
        // 2^60 space: 2000 draws must be collision-free in practice.
        $this->assertCount(2000, $seen);
        $this->assertTrue(LabelGenerator::isValidLabel('abcdefgh2345'));
        $this->assertFalse(LabelGenerator::isValidLabel('abcdefgh234'));   // too short
        $this->assertFalse(LabelGenerator::isValidLabel('abcdefgh23451')); // digit 1 not in alphabet
        $this->assertFalse(LabelGenerator::isValidLabel('ABCDEFGH2345'));  // uppercase not allowed
    }
}
