<?php

namespace App\Console\Commands;

use App\Models\CommissionLog;
use Illuminate\Console\Command;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CheckCommission extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:commission';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '返佣服务';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $this->autoCheck();
        $this->autoPayCommission();
    }

    public function autoCheck()
    {
        if ((int)admin_setting('commission_auto_check_enable', 1)) {
            Order::where('commission_status', 0)
                ->where('invite_user_id', '!=', NULL)
                ->where('status', 3)
                ->where('updated_at', '<=', strtotime('-3 day', time()))
                ->update([
                    'commission_status' => 1
                ]);
        }
    }

    public function autoPayCommission()
    {
        $orders = Order::where('commission_status', 1)
            ->where('invite_user_id', '!=', NULL)
            ->get();
        foreach ($orders as $order) {
            try{
                DB::beginTransaction();
                // SB-MONEY-005: the candidate list is only a snapshot.
                // Lock the order row and re-verify inside the payout
                // transaction that it is still a completed order queued
                // for payout — otherwise an admin status reset or a
                // second concurrent run pays the same commission twice,
                // and orders that were never paid can be paid out here.
                $order = Order::whereKey($order->id)->lockForUpdate()->first();
                if (!$order
                    || (int) $order->status !== Order::STATUS_COMPLETED
                    || (int) $order->commission_status !== 1
                    || !$order->invite_user_id) {
                    DB::rollBack();
                    continue;
                }
                if (!$this->payHandle($order->invite_user_id, $order)) {
                    DB::rollBack();
                    continue;
                }
                $order->commission_status = 2;
                if (!$order->save()) {
                    DB::rollBack();
                    continue;
                }
                DB::commit();
            } catch (\Exception $e){
                DB::rollBack();
                Log::error('commission.payout.order_failed', [
                    'order_id' => $order->id,
                    'exception' => $e,
                ]);
                continue;
            }
        }
    }

    public function payHandle($inviteUserId, Order $order)
    {
        $level = 3;
        if ((int)admin_setting('commission_distribution_enable', 0)) {
            $commissionShareLevels = [
                0 => (int)admin_setting('commission_distribution_l1'),
                1 => (int)admin_setting('commission_distribution_l2'),
                2 => (int)admin_setting('commission_distribution_l3')
            ];
        } else {
            $commissionShareLevels = [
                0 => 100
            ];
        }
        for ($l = 0; $l < $level; $l++) {
            $inviter = User::find($inviteUserId);
            if (!$inviter) {
                // F-P-01-13: a missing FIRST-level inviter means the
                // commission was not paid at all. Returning true here
                // let the caller stamp the order commission_status=2
                // (settled) even though nobody received anything, and
                // the unpaid commission was never retried. Report
                // failure so the order stays queued (status 1). A
                // missing inviter at deeper levels only means the
                // invite chain ends there, which is a normal stop.
                if ($l === 0) {
                    Log::error('commission.payout.inviter_missing', [
                        'order_id' => $order->id,
                        'trade_no' => $order->trade_no,
                        'invite_user_id' => $inviteUserId,
                    ]);
                    return false;
                }
                continue;
            }
            if (!isset($commissionShareLevels[$l])) continue;
            // SB-MONEY-011: integer-cent share (was a float product).
            $commissionBalance = \App\Utils\MoneyAmount::percentOf((int) $order->commission_balance, $commissionShareLevels[$l]);
            if ($commissionBalance === null) {
                Log::error('commission.payout.invalid_share_percent', [
                    'order_id' => $order->id,
                    'trade_no' => $order->trade_no,
                    'level' => $l,
                    'invite_user_id' => $inviteUserId,
                    'commission_balance' => (int) $order->commission_balance,
                    'share_percent' => $commissionShareLevels[$l],
                ]);
                return false;
            }
            if (!$commissionBalance) continue;
            // SB-MONEY-005 (index hardening): one payout row per
            // (order, level), backed by the unique key added in
            // migration 000012. If this level is already on the books
            // (e.g. an admin re-queued an order whose payout had in
            // fact completed), the money for it must NOT move again —
            // skip the increment and the row, but keep walking the
            // invite chain so the remaining levels stay consistent.
            $alreadyPaid = CommissionLog::where('trade_no', $order->trade_no)
                ->where('level', $l)
                ->exists();
            if ($alreadyPaid) {
                $inviteUserId = $inviter->invite_user_id;
                continue;
            }
            if ((int)admin_setting('withdraw_close_enable', 0)) {
                $inviter->increment('balance', $commissionBalance);
            } else {
                $inviter->increment('commission_balance', $commissionBalance);
            }
            if (!$inviter->save()) {
                DB::rollBack();
                return false;
            }
            // R2-P3-056 (F-P-12-26): CommissionLog is mass-assignment closed; forceCreate with a server-built set.
            CommissionLog::forceCreate([
                'invite_user_id' => $inviteUserId,
                'user_id' => $order->user_id,
                'trade_no' => $order->trade_no,
                'order_amount' => $order->total_amount,
                'get_amount' => $commissionBalance,
                'level' => $l
            ]);
            $inviteUserId = $inviter->invite_user_id;
            // update order actual commission balance
            $order->actual_commission_balance = $order->actual_commission_balance + $commissionBalance;
        }
        return true;
    }

}
