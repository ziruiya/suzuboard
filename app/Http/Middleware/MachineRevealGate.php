<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * F-P-06-33 convergence batch, condition 4 (independent permission):
 * the machine credential reveal endpoints sit behind their own
 * permission bit on top of the admin guard — an allowlist of admin
 * user ids in the `machine_reveal_admin_ids` setting, following the
 * Log3InvestigationGate precedent. The bit is fail-closed: with no
 * allowlist configured, nobody may reveal (or redeem a reveal
 * ticket for) a machine credential.
 */
class MachineRevealGate
{
    public function handle(Request $request, Closure $next): mixed
    {
        $actorId = (string) (auth()->id() ?? '');
        $setting = DB::table('v2_settings')->where('name', 'machine_reveal_admin_ids')->value('value');
        $raw = is_string($setting) ? trim($setting) : '';
        $allowed = array_values(array_filter(array_map(
            static fn (string $id): string => trim($id),
            explode(',', $raw),
        ), static fn (string $id): bool => $id !== ''));

        abort_unless($actorId !== '' && in_array($actorId, $allowed, true), 403, 'Machine reveal permission denied.');

        return $next($request);
    }
}
