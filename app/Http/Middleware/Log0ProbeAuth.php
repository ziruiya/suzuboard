<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * F-P-11-49: route-layer authentication for the LOG-0 probe ingest.
 *
 * The ingest route previously declared no middleware at all, so its only
 * authentication lived inside Log0IngestController. This middleware makes
 * the gate explicit at the route layer using the exact same check the
 * controller has always run (X-Log0-Probe point name -> per-point bearer
 * key from config('log0.probe_keys'), compared with hash_equals, 401
 * {'message' => 'Unauthorized'} on any mismatch). The controller keeps
 * its own identical check as defense in depth; authenticated probes see
 * no behaviour change.
 */
class Log0ProbeAuth
{
    public function handle(Request $request, Closure $next)
    {
        $point = $request->header('X-Log0-Probe');
        $keys = config('log0.probe_keys');
        $expected = is_string($point) ? ($keys[$point] ?? null) : null;
        if (!is_string($expected) || $expected === '' || !hash_equals($expected, $request->bearerToken() ?? '')) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}
