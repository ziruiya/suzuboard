<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Services\Pool\PoolIssuanceGuard;
use App\Services\Pool\SubscribeUrlRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * S6 distribution surface (council3 verdict 2026-12-19 section 2.2):
 * the APK / client remote name list, per authenticated user.
 *
 * Contract frozen by the verdict:
 *  - authentication is the panel's existing user auth (the 'user'
 *    middleware / sanctum guard on the V1 user route group);
 *  - the response contains ONLY the requesting user's own cohort
 *    labels (fqdn + slot_role + state), PRIMARY first — never the
 *    whole pool, never another cohort's names;
 *  - every name passes PoolIssuanceGuard, so QUARANTINED / RESERVE /
 *    RETIRED labels and labels on disabled parent domains are never
 *    issued;
 *  - a user with no cohort gets an empty set plus an explicit status
 *    field — there is NO fallback to the full pool (unlike the legacy
 *    subscribe URL fallback, which does not apply to this surface).
 */
class PoolDistributionController extends Controller
{
    public function names(Request $request, SubscribeUrlRenderer $renderer, PoolIssuanceGuard $guard)
    {
        $user = Auth::guard('sanctum')->user();
        $cohort = $user ? $renderer->cohortForUser((int) $user->id) : null;
        if (!$cohort) {
            return $this->success([
                'status' => 'no_cohort',
                'cohort_id' => null,
                'names' => [],
            ]);
        }
        $names = $guard->issuableLabelsForCohort($cohort);
        return $this->success([
            'status' => $names === [] ? 'no_issuable_name' : 'ok',
            'cohort_id' => (int) $cohort->id,
            'names' => $names,
        ]);
    }
}
