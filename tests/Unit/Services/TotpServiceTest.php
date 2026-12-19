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
        $this->assertCount(10, array_unique($codes));
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{5}-[A-Z2-9]{5}$/', $codes[0]);
        $this->assertTrue($service->consume($user, strtolower(str_replace('-', ' ', $codes[0]))));
        $this->assertFalse($service->consume($user, $codes[0]));
    }
}
