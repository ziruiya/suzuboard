<?php

namespace App\Http\Controllers\V1\User;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\TicketWithdraw;
use App\Models\CommissionWithdrawal;
use App\Models\User;
use App\Utils\Dict;
use App\Utils\Helper;
use Illuminate\Support\Facades\DB;

/**
 * Commission withdrawal requests.
 *
 * Migrated out of the old user TicketController in v1.4.57: a withdrawal
 * used to open a support ticket as its processing artifact. The ticket
 * system is removed; the withdrawal is now only the structured record
 * (SB-MONEY-016 semantics unchanged — amount frozen in the same
 * transaction, one pending request per user), and admins process it in
 * the commission-withdraw console. The route path is unchanged because
 * the compiled user SPA calls it as-is.
 */
class WithdrawController extends Controller
{
    public function withdraw(TicketWithdraw $request)
    {
        if ((int) admin_setting('withdraw_close_enable', 0)) {
            return $this->fail([400, 'Unsupported withdraw']);
        }
        if (
            !in_array(
                $request->input('withdraw_method'),
                admin_setting('commission_withdraw_method', Dict::WITHDRAW_METHOD_WHITELIST_DEFAULT)
            )
        ) {
            return $this->fail([422, __('Unsupported withdrawal method')]);
        }
        $limit = admin_setting('commission_withdraw_limit', 100);
        try {
            DB::transaction(function () use ($request, $limit) {
                $user = User::lockForUpdate()->find($request->user()->id);
                if (!$user) {
                    throw new ApiException(__('The user does not exist'));
                }
                if (CommissionWithdrawal::where('user_id', $user->id)
                    ->where('status', CommissionWithdrawal::STATUS_PENDING)
                    ->exists()) {
                    throw new ApiException(__('You already have a pending withdrawal request'));
                }
                $available = CommissionWithdrawal::availableCommission($user);
                if ($limit > ($available / 100)) {
                    throw new ApiException(__('The current required minimum withdrawal commission is :limit', ['limit' => $limit]));
                }
                CommissionWithdrawal::create([
                    'user_id' => $user->id,
                    'reference' => 'CW-' . Helper::guid(),
                    'amount_cents' => $available,
                    'method' => $request->input('withdraw_method'),
                    'account' => $request->input('withdraw_account'),
                    'status' => CommissionWithdrawal::STATUS_PENDING,
                ]);
            });
        } catch (ApiException $e) {
            return $this->fail([422, $e->getMessage()]);
        }
        return $this->success(true);
    }
}
