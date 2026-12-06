<?php

namespace App\Http\Middleware;

use App\Models\ServerMachine;
use App\Support\AuthTransport;
use App\Support\TokenMatcher;
use Closure;
use Illuminate\Http\Request;

class Log3DestlogMachineAuth
{
    public function handle(Request $request, Closure $next)
    {
        if (!AuthTransport::apply($request, allowPartial: true)) {
            return response()->json(['message' => 'Machine authentication required'], 401);
        }

        $machineId = $request->input('machine_id');
        $token = $request->input('token');
        if (!is_numeric($machineId) || !is_string($token) || $token === '') {
            return response()->json(['message' => 'Machine authentication required'], 401);
        }
        $machine = ServerMachine::query()->find((int) $machineId);
        if (!TokenMatcher::matches($machine?->token, $token)) {
            return response()->json(['message' => 'Machine not found or invalid token'], 401);
        }
        if (!$machine->is_active) {
            return response()->json(['message' => 'Machine is disabled'], 403);
        }
        $request->attributes->set('machine_info', $machine);

        return $next($request);
    }
}
