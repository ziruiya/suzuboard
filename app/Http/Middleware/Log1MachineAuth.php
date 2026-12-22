<?php

namespace App\Http\Middleware;

use App\Models\ServerMachine;
use App\Support\AuthTransport;
use App\Support\TokenMatcher;
use Closure;
use Illuminate\Http\Request;

/**
 * F-P-12-01: route-layer machine authentication for the diagnostics
 * log1/logs ingest endpoints, mirroring the explicit middleware the
 * Log3 browse/destlog routes already carry. Responses keep the Log1
 * ack shape ({ack, code}) that the fleet protocol and its tests rely
 * on: 401 INVALID_MACHINE for missing/invalid credentials and 403
 * MACHINE_DISABLED for a disabled machine - exactly the outcomes the
 * ingest controller itself produced as its only line of defence. The
 * controller's internal checks (node deliverability, per-type machine
 * verification) remain in place as a second layer.
 */
class Log1MachineAuth
{
    public function handle(Request $request, Closure $next)
    {
        // Scope: only the two known ingest report types are machine-
        // authenticated at the route layer. Unknown or missing types
        // deliberately keep the controller's P05 semantics (422
        // INVALID_REPORT regardless of credentials, refusal counted
        // only after the controller's own authentication), and
        // non-JSON bodies keep its 415 handling.
        $decoded = json_decode((string) $request->getContent());
        $type = $decoded instanceof \stdClass ? ($decoded->type ?? null) : null;
        if ($type !== 'diag.m1.v1' && $type !== \App\Services\Log2\Schema::TYPE) {
            return $next($request);
        }

        if (!AuthTransport::apply($request, allowPartial: true)) {
            return $this->deny(401, 'INVALID_MACHINE');
        }

        $machineId = $request->input('machine_id');
        $token = $request->input('token');
        if (!is_numeric($machineId) || !is_string($token) || $token === '') {
            return $this->deny(401, 'INVALID_MACHINE');
        }

        $machine = ServerMachine::query()->find((int) $machineId);
        if (!$machine || !TokenMatcher::matches($machine->token, $token)) {
            return $this->deny(401, 'INVALID_MACHINE');
        }
        if (!$machine->is_active) {
            return $this->deny(403, 'MACHINE_DISABLED');
        }

        $request->attributes->set('machine_info', $machine);

        return $next($request);
    }

    private function deny(int $status, string $code)
    {
        return response()->json(['ack' => false, 'code' => $code], $status);
    }
}
