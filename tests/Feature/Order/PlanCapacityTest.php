<?php

namespace Tests\Feature\Order;

use App\Exceptions\ApiException;
use App\Jobs\OrderHandleJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PlanService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\DatabaseIsolation;
use Tests\TestCase;

class PlanCapacityTest extends TestCase
{
    private string $file;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir() . '/panel_test_' . bin2hex(random_bytes(12)) . '.sqlite';
        fclose(fopen($this->file, 'x'));
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->file,
            'database.connections.sqlite.transaction_mode' => 'IMMEDIATE',
            'database.connections.sqlite.busy_timeout' => 5000,
            'cache.stores.redis' => ['driver' => 'array'],
        ]);
        DB::purge('sqlite');
        DatabaseIsolation::verify(DB::connection());
        $this->artisan('migrate')->assertSuccessful();
        // R6/F4: the scoped Setting instance can be resolved during the
        // migrate run and latch a failed load attempted before the
        // settings table existed; the traffic-reset policy gate
        // (fail-closed) then reports unavailable for the whole test.
        // Reset scoped instances so the first real read loads against
        // the migrated store - the product fail-closed form is untouched.
        $this->app->forgetScopedInstances();
        $this->plan = Plan::create([
            'name' => 'Capacity', 'transfer_enable' => 200, 'show' => 1,
            'sell' => 1, 'renew' => 1, 'capacity_limit' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 29],
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        if (isset($this->file) && is_file($this->file)) {
            unlink($this->file);
        }
        parent::tearDown();
    }

    private function buyer(bool $subscriber = false, ?int $expiry = 0): User
    {
        return User::forceCreate([
            'email' => Str::random(16) . '@example.com', 'password' => bcrypt('test'),
            'uuid' => (string) Str::uuid(), 'token' => bin2hex(random_bytes(16)),
            'plan_id' => $subscriber ? $this->plan->id : null, 'expired_at' => $expiry,
        ]);
    }

    private function buy(User $buyer): Order
    {
        return OrderService::createFromRequest($buyer, $this->plan, Plan::PERIOD_MONTHLY);
    }

    private function assertFull(User $buyer): void
    {
        $this->assertFalse((new PlanService($this->plan))->isPlanAvailableForUser($this->plan, $buyer));
        try {
            $this->buy($buyer);
            $this->fail('Expected capacity refusal');
        } catch (ApiException $e) {
            // Behaviour, not display copy: the refusal is an ApiException
            // and it must have persisted no order for this buyer. The
            // exception message text is presentation and is deliberately
            // not compared, so a wording/translation change cannot
            // false-red this test.
            $this->assertSame(0, Order::where('user_id', $buyer->id)->count());
        }
    }

    private function oldOrder(int $status): Order
    {
        $order = $this->buy($this->buyer());
        $order->forceFill(['created_at' => time() - 10800, 'status' => $status,
            'paid_at' => $status === Order::STATUS_PROCESSING ? time() - 10800 : null])->save();
        $this->assertLessThanOrEqual(time() - 10800, $order->refresh()->created_at);
        return $order;
    }

    public function test_processing_holds_seat(): void
    {
        $this->oldOrder(Order::STATUS_PROCESSING);
        $this->assertFull($this->buyer());
    }

    public function test_pending_releases_only_on_cancellation(): void
    {
        $order = $this->oldOrder(Order::STATUS_PENDING);
        $buyer = $this->buyer();
        $this->assertFull($buyer);
        (new OrderHandleJob($order->trade_no))->handle();
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->refresh()->status);
        $this->assertTrue($this->buy($buyer)->exists);
    }

    public function test_expired_buyer_needs_and_reserves_a_seat(): void
    {
        $holder = $this->buyer(true, null);
        $expired = $this->buyer(true, time() - 60);
        $this->assertFull($expired);
        $holder->forceFill(['expired_at' => time() - 60])->save();
        $this->plan->update(['sell' => 0]);
        $this->assertTrue((new PlanService($this->plan))->isPlanAvailableForUser($this->plan, $expired));
        $this->assertTrue($this->buy($expired)->exists);
        $this->plan->update(['sell' => 1]);
        $this->assertFull($this->buyer());
    }

    public function test_renewal_takes_over_when_active_seat_expires(): void
    {
        $holder = $this->buyer(true, time() + 3600);
        $order = $this->buy($holder);
        $this->assertSame(Order::TYPE_RENEWAL, (int) $order->type);
        $this->plan->update(['capacity_limit' => 2]);
        $this->assertTrue((new PlanService($this->plan))->hasCapacity($this->plan));
        $this->plan->update(['capacity_limit' => 1]);
        $holder->forceFill(['expired_at' => time() - 60])->save();
        $this->assertFull($this->buyer());
    }

    public function test_renew_switch_still_blocks_same_plan(): void
    {
        $this->plan->update(['renew' => 0]);
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage(__('This subscription cannot be renewed, please change to another subscription'));
        $this->buy($this->buyer(true, null));
    }

    public function test_last_seat_race(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires pcntl');
        }
        $buyers = [$this->buyer(), $this->buyer()];
        DB::purge('sqlite');
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);
        $mine = $this->file . ($pid ? '.parent' : '.child');
        $peer = $this->file . ($pid ? '.child' : '.parent');
        try {
            // Start barrier built only from files: both processes signal
            // readiness and wait for the peer before buying, so the two
            // purchases genuinely race. This deliberately does NOT hook
            // the implementation's transaction structure (the previous
            // version gated on beforeStartingTransaction, so an
            // implementation that stops using that hook would have
            // failed this fixture instead of the behaviour).
            touch($mine . '.ready');
            $deadline = microtime(true) + 10;
            while (!is_file($peer . '.ready') && microtime(true) < $deadline) {
                usleep(1000);
            }
            if (!is_file($peer . '.ready')) {
                throw new \RuntimeException('Barrier failed');
            }
            $this->buy($buyers[$pid ? 0 : 1]);
            $result = 'created';
        } catch (\Throwable $e) {
            // Classify by exception type, not by message text: any
            // ApiException from buy() in this scenario is the capacity
            // refusal; anything else surfaces verbatim and fails below.
            $result = $e instanceof ApiException ? 'full' : $e->getMessage();
        }
        if (!$pid) {
            file_put_contents($mine, $result);
            exit(0);
        }
        pcntl_waitpid($pid, $status);
        $results = [$result, file_get_contents($peer)];
        foreach ([$mine, $peer, $mine . '.ready', $peer . '.ready'] as $cleanup) {
            if (is_file($cleanup)) {
                unlink($cleanup);
            }
        }
        $this->assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
        $this->assertEqualsCanonicalizing(['created', 'full'], $results);
        $this->assertSame(1, Order::where('plan_id', $this->plan->id)->where('status', Order::STATUS_PENDING)->count());
    }
}
