<?php

namespace Tests\Unit\Services;

use App\Services\Auth\TotpService;
use Illuminate\Support\Carbon;
use Tests\TotpTestCase;

class TotpServiceTest extends TotpTestCase
{
    public function test_sha1_vectors_window_and_replay(): void
    {
        $service = new TotpService();
        $credential = $this->enroll($this->makeUser());
        foreach ([59 => '287082', 1111111109 => '081804', 1234567890 => '005924'] as $time => $code) {
            $this->travelTo(Carbon::createFromTimestamp($time));
            $this->assertFalse($service->verify($credential, '999999'));
            $this->assertTrue($service->verify($credential, $code));
            $this->assertFalse($service->verify($credential, $code));
            $this->assertSame(intdiv($time, 30), $credential->fresh()->last_used_step);
        }
        foreach ([-60, -30, 30, 60] as $delta) {
            $this->travelTo(Carbon::createFromTimestamp(1234567890 + $delta));
            $this->assertSame(abs($delta) === 30, $service->verify($this->enroll($this->makeUser()), '005924'));
        }
    }

    public function test_recovery_normalization_and_atomic_consumption(): void
    {
        $service = new TotpService();
        $user = $this->makeUser();
        $codes = $service->generateSet($user);
        // F-TP-26-24: the set size itself is pinned, not only the
        // unique count (11 distinct codes must fail here).
        $this->assertCount(10, $codes);
        $this->assertCount(10, array_unique($codes));
        // F-TP-26-25: EVERY code must be well-formed, not just the first.
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^[A-Z2-9]{5}-[A-Z2-9]{5}$/', $code);
        }
        $this->assertTrue($service->consume($user, strtolower(str_replace('-', ' ', $codes[0]))));
        $this->assertFalse($service->consume($user, $codes[0]));
    }

    public function test_failed_recovery_attempt_consumes_nothing(): void
    {
        // F-TP-26-25: a wrong recovery code must fail AND must not burn
        // any real code - the whole set stays usable afterwards.
        $service = new TotpService();
        $user = $this->makeUser();
        $codes = $service->generateSet($user);

        $wrong = 'ZZZZZ-ZZZZZ';
        $this->assertNotContains($wrong, $codes);
        $this->assertFalse($service->consume($user, $wrong));
        $this->assertFalse($service->consume($user, 'not-a-code'));

        $this->assertTrue($service->consume($user, $codes[1]));
        $this->assertFalse($service->consume($user, $codes[1]));
    }
}
