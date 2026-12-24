<?php

namespace Tests\Feature\Order;

use App\Http\Controllers\V2\Admin\OrderController as AdminOrderController;
use App\Http\Requests\Admin\OrderUpdate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\DatabaseIsolation;
use Tests\TestCase;

class A015AdminOrderUpdateRaceTest extends TestCase
{
    private string $file;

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
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        if (isset($this->file) && is_file($this->file)) {
            unlink($this->file);
        }
        parent::tearDown();
    }

    private function seedCompletedOrder(int $commissionStatus = 1): Order
    {
        $user = User::forceCreate([
            'email' => 'order-race-' . Str::random(8) . '@example.test',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $plan = Plan::create([
            'group_id' => null,
            'transfer_enable' => 100,
            'name' => 'Order Update Race Plan',
            'speed_limit' => null,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 1000],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        return Order::forceCreate([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'A015RACE' . Str::upper(Str::random(10)),
            'total_amount' => 1000,
            'balance_amount' => 0,
            'status' => Order::STATUS_COMPLETED,
            'commission_status' => $commissionStatus,
            'commission_balance' => 200,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    /**
     * F-TP-11-25: prove the child is genuinely blocked inside update()
     * before the parent commits, instead of assuming it from a fixed
     * sleep. While the parent still holds its transaction, observe a
     * stability window: the child must stay alive, and its entered
     * barrier must stay empty (the child overwrites it with the JSON
     * result only after update() returns). A child that could proceed
     * (no lock held) finishes in milliseconds and fails this check, so
     * a serial-after-the-fact execution can no longer pass as a race.
     */
    private function childProvenBlockedOnLock(int $pid, string $enteredBarrier): bool
    {
        $deadline = microtime(true) + 10;
        while (!is_file($enteredBarrier) && microtime(true) < $deadline) {
            usleep(1000);
        }
        if (!is_file($enteredBarrier)) {
            return false;
        }
        $stableUntil = microtime(true) + 0.3;
        while (microtime(true) < $stableUntil) {
            if (is_file($enteredBarrier) && (string) file_get_contents($enteredBarrier) !== '') {
                return false; // child already returned: it never blocked
            }
            if (function_exists('posix_kill') && !@posix_kill($pid, 0)) {
                return false; // child exited during the window
            }
            usleep(5000);
        }
        return true;
    }

    public function test_dual_process_concurrent_update_blocks_second_request_on_post_lock_state(): void
    {
        // DB-09 gate: explicit skip locally, hard failure in CI / dedicated runs.
        DatabaseIsolation::requirePcntl('A015AdminOrderUpdateRaceTest');

        $order = $this->seedCompletedOrder(1);
        $lockedBarrier = $this->file . '.locked';
        $childEnteredBarrier = $this->file . '.child_ready';

        DB::purge('sqlite');
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);

        if ($pid > 0) {
            // Parent process: enters update() first, holds the transaction/row lock
            // while transitioning commission_status -> 2, signals child to enter
            // update() concurrently against the locked row, then commits.
            $blockedVerified = false;
            Order::saving(function () use ($lockedBarrier, $childEnteredBarrier, $pid, &$blockedVerified): void {
                touch($lockedBarrier);
                $blockedVerified = $this->childProvenBlockedOnLock($pid, $childEnteredBarrier);
            });

            $req = OrderUpdate::create('/', 'POST', [
                'trade_no' => $order->trade_no,
                'commission_status' => 2,
            ]);
            $response = (new AdminOrderController())->update($req);
            Order::flushEventListeners();

            pcntl_waitpid($pid, $status);
            $childData = json_decode((string) file_get_contents($childEnteredBarrier), true);
            @unlink($lockedBarrier);
            @unlink($childEnteredBarrier);

            $this->assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
            $this->assertTrue($blockedVerified, 'child was not proven blocked on the lock before the parent committed');
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(400, $childData['status'] ?? null);
            // F-TP-11-27: assert the rejection semantics, not the exact
            // UI wording - a copy edit must not turn the race test red.
            // (Final state below pins WHICH rejection fired.)
            $this->assertNotEmpty($childData['message'] ?? null);
            $this->assertNotSame('barrier timeout', $childData['message'] ?? null);
            $this->assertSame(2, (int) Order::findOrFail($order->id)->commission_status);
        } else {
            // Child process: waits until parent holds the lock inside DB::transaction,
            // signals that it is entering update(), then contends for the lock.
            $deadline = microtime(true) + 10;
            while (!is_file($lockedBarrier) && microtime(true) < $deadline) {
                usleep(1000);
            }
            if (!is_file($lockedBarrier)) {
                file_put_contents($childEnteredBarrier, json_encode(['status' => 500, 'message' => 'barrier timeout']));
                exit(1);
            }

            DB::connection()->beforeStartingTransaction(function () use ($childEnteredBarrier): void {
                touch($childEnteredBarrier);
            });

            $req = OrderUpdate::create('/', 'POST', [
                'trade_no' => $order->trade_no,
                'commission_status' => 0,
            ]);
            $response = (new AdminOrderController())->update($req);
            $payload = json_decode((string) $response->getContent(), true);

            file_put_contents($childEnteredBarrier, json_encode([
                'status' => $response->getStatusCode(),
                'message' => $payload['message'] ?? null,
            ]));
            exit(0);
        }
    }

    public function test_concurrent_order_cancellation_blocks_queueing_for_commission_after_lock(): void
    {
        // DB-09 gate: explicit skip locally, hard failure in CI / dedicated runs.
        DatabaseIsolation::requirePcntl('A015AdminOrderUpdateRaceTest');

        $order = $this->seedCompletedOrder(0);
        $lockedBarrier = $this->file . '.cancel_locked';
        $childEnteredBarrier = $this->file . '.cancel_child';

        DB::purge('sqlite');
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);

        if ($pid > 0) {
            $blockedVerified = false;
            DB::transaction(function () use ($order, $lockedBarrier, $childEnteredBarrier, $pid, &$blockedVerified): void {
                $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                touch($lockedBarrier);
                $blockedVerified = $this->childProvenBlockedOnLock($pid, $childEnteredBarrier);
                $locked->status = Order::STATUS_CANCELLED;
                $locked->save();
            });

            pcntl_waitpid($pid, $status);
            $childData = json_decode((string) file_get_contents($childEnteredBarrier), true);
            @unlink($lockedBarrier);
            @unlink($childEnteredBarrier);

            $this->assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
            $this->assertTrue($blockedVerified, 'child was not proven blocked on the lock before the parent committed');
            $this->assertSame(400, $childData['status'] ?? null);
            // F-TP-11-27: semantics over exact wording (see above).
            $this->assertNotEmpty($childData['message'] ?? null);
            $this->assertNotSame('barrier timeout', $childData['message'] ?? null);
            $this->assertSame(0, (int) Order::findOrFail($order->id)->commission_status);
        } else {
            $deadline = microtime(true) + 10;
            while (!is_file($lockedBarrier) && microtime(true) < $deadline) {
                usleep(1000);
            }
            if (!is_file($lockedBarrier)) {
                file_put_contents($childEnteredBarrier, json_encode(['status' => 500, 'message' => 'barrier timeout']));
                exit(1);
            }

            DB::connection()->beforeStartingTransaction(function () use ($childEnteredBarrier): void {
                touch($childEnteredBarrier);
            });

            $req = OrderUpdate::create('/', 'POST', [
                'trade_no' => $order->trade_no,
                'commission_status' => 1,
            ]);
            $response = (new AdminOrderController())->update($req);
            $payload = json_decode((string) $response->getContent(), true);

            file_put_contents($childEnteredBarrier, json_encode([
                'status' => $response->getStatusCode(),
                'message' => $payload['message'] ?? null,
            ]));
            exit(0);
        }
    }
}
