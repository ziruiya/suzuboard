<?php

namespace App\Http\Middleware;

use App\Models\ServerMachine;
use App\Support\AuthTransport;
use App\Support\TokenMatcher;
use Closure;
use Illuminate\Http\Request;

/**
 * F-P-12-06: route-layer machine authentication for the
 * server/machine endpoint group (nodes/status and the relay agent
 * channel), whose controllers previously each carried the group's
 * only authentication. The check mirrors the controllers' own
 * authenticateMachine() semantics exactly - same AuthTransport
 * handling, same 422 for a missing/invalid machine_id, same 403
 * 'Machine not found or disabled' for bad credentials or a disabled
 * machine - so adding the route layer changes no client-visible
 * outcome for legitimate or illegitimate callers; it makes the
 * guard explicit at the routing layer, consistent with the sibling
 * 'server' group's server.v2 middleware. Controllers keep their
 * internal check as a second layer. ('server.v2' itself cannot be
 * reused here: its machine branch requires a node_id, which these
 * machine-level endpoints do not carry.)
 */
class ServerMachineAuth
{
    public function handle(Request $request, Closure $next)
    {
        // NODE-AUTH-TRANSPORT-01 (fix A): the node sends the machine
        // token in the X-Machine-Token header while machine_id stays in
        // the body (F-N-24-01). Partial transport carries body fields
        // without a header counterpart through, still cross-checked;
        // verification stays downstream (TokenMatcher + is_active).
        if (!AuthTransport::apply($request, allowPartial: true)) {
            abort(403, 'Machine not found or disabled');
        }

        $request->validate([
            'machine_id' => 'required|integer',
        ]);

        $machine = ServerMachine::where('id', $request->input('machine_id'))->first();

        if (!TokenMatcher::matches($machine?->token, $request->input('token')) || !$machine->is_active) {
            abort(403, 'Machine not found or disabled');
        }

        $machine->forceFill(['last_seen_at' => now()->timestamp])->saveQuietly();
        $request->attributes->set('machine_info', $machine);

        return $next($request);
    }
}
