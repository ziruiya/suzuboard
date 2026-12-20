<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Log3InvestigationGate
{
    public function handle(Request $request, Closure $next): mixed
    {
        $actorId = (string) (auth()->id() ?? '');
        $setting = DB::table('v2_settings')->where('name', 'log3_investigation_admin_ids')->value('value');
        $raw = is_string($setting) ? trim($setting) : '';
        $allowed = array_values(array_filter(array_map(
            static fn (string $id): string => trim($id),
            explode(',', $raw),
        ), static fn (string $id): bool => $id !== ''));

        abort_unless($actorId !== '' && in_array($actorId, $allowed, true), 403, 'LOG-3 investigation permission denied.');

        $reason = \App\Support\Log3Reason::decodeFromHeader($request->header('X-Log3-Reason'));
        if (!is_string($reason) || trim($reason) === '') {
            $reason = $request->query('reason');
        }
        if (!is_string($reason) || trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => 'X-Log3-Reason header or reason parameter is required.',
            ]);
        }
        $request->attributes->set('log3_access_reason', trim($reason));

        return $next($request);
    }
}
