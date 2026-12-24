<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\CommissionLogResource;
use App\Http\Resources\InviteCodeResource;
use App\Models\CommissionLog;
use App\Models\GuestIdentity;
use App\Models\InviteCode;
use App\Models\Order;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InviteController extends Controller
{
    public function save(Request $request)
    {
        // Guest-support identities (chief review P1-1) are
        // messaging-only shadow accounts: if they could mint invite
        // codes, anyone could self-issue a code and walk straight
        // through invite_force registration, so save() refuses while
        // the guest marker exists. Conversion deletes the marker and
        // the same account invites normally again.
        if (GuestIdentity::isGuest($request->user()->id)) {
            return $this->fail([400, __('Guest accounts cannot create invite codes')]);
        }

        $userId = $request->user()->id;
        $limit = admin_setting('invite_gen_limit', 5);

        return DB::transaction(function () use ($userId, $limit) {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            if ($user->codes()->where('status', InviteCode::STATUS_UNUSED)->count() >= $limit) {
                return $this->fail([400, __('The maximum number of creations has been reached')]);
            }

            $inviteCode = new InviteCode();
            $inviteCode->user_id = $user->id;
            $inviteCode->code = Helper::randomChar(8);
            return $this->success($inviteCode->save());
        });
    }

    public function details(Request $request)
    {
        // F-P-04-35: validated pagination — current >= 1,
        // page_size clamped to [10, 100].
        $current = is_numeric($request->input('current')) ? max(1, (int) $request->input('current')) : 1;
        $pageSize = is_numeric($request->input('page_size'))
            ? min(100, max(10, (int) $request->input('page_size'))) : 10;
        $builder = CommissionLog::where('invite_user_id', $request->user()->id)
            ->where('get_amount', '>', 0)
            ->orderBy('created_at', 'DESC');
        $total = $builder->count();
        $details = $builder->forPage($current, $pageSize)
            ->get();
        return response([
            'data' => CommissionLogResource::collection($details),
            'total' => $total
        ]);
    }

    public function fetch(Request $request)
    {
        $commission_rate = admin_setting('invite_commission', 10);
        $user = User::find($request->user()->id)
                ->load(['codes' => fn($query) => $query->where('status', 0)]);
        if ($user->commission_rate) {
            $commission_rate = $user->commission_rate;
        }
        $uncheck_commission_balance = (int)Order::where('status', 3)
            ->where('commission_status', 0)
            ->where('invite_user_id', $user->id)
            ->sum('commission_balance');
        if (admin_setting('commission_distribution_enable', 0)) {
            $uncheck_commission_balance = $uncheck_commission_balance * (admin_setting('commission_distribution_l1') / 100);
        }
        $stat = [
            //已注册用户数
            (int)User::where('invite_user_id', $user->id)->count(),
            //有效的佣金
            (int)CommissionLog::where('invite_user_id', $user->id)
                ->sum('get_amount'),
            //确认中的佣金
            $uncheck_commission_balance,
            //佣金比例
            (int)$commission_rate,
            //可用佣金
            (int)$user->commission_balance
        ];
        $data = [
            'codes' => InviteCodeResource::collection($user->codes),
            'stat' => $stat
        ];
        return $this->success($data);
    }
}
