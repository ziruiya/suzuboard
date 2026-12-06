<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Server as ServerModel;
use App\Services\ServerService;
use App\Support\AuthTransport;
use App\Support\TokenMatcher;
use Closure;
use Illuminate\Http\Request;

/**
 * @deprecated use {@see ServerV2}
 */
class Server
{
    public function handle(Request $request, Closure $next, ?string $nodeType = null)
    {
        if (!AuthTransport::apply($request)) {
            throw new ApiException('Invalid token', 401);
        }

        $machineAuth = $request->headers->has('x-machine-id');
        $rules = [
            'token' => [
                'string', 'required',
                function ($attribute, $value, $fail) {
                    if (!TokenMatcher::matches(admin_setting('server_token'), $value)) {
                        $fail("Invalid {$attribute}");
                    }
                },
            ],
            'node_id' => 'required',
            'node_type' => [
                'nullable',
                function ($attribute, $value, $fail) use ($request) {
                    if ($value === 'v2node') {
                        $value = null;
                    }
                    if (!ServerModel::isValidType($value)) {
                        $fail('Invalid node type specified');
                        return;
                    }
                    $request->merge([$attribute => ServerModel::normalizeType($value)]);
                },
            ]
        ];
        if ($machineAuth) {
            unset($rules['token']);
        }
        $request->validate($rules);

        $nodeType = $request->input('node_type', $nodeType);
        $normalizedNodeType = ServerModel::normalizeType($nodeType);
        if ($machineAuth) {
            app(ServerV2::class)->authenticateByMachine($request);
            $serverInfo = $request->attributes->get('node_info');
            if ($serverInfo && (!ServerService::isAgentDeliverable($serverInfo)
                || ($normalizedNodeType && $serverInfo->type !== $normalizedNodeType))) {
                $serverInfo = null;
            }
        } else {
            $serverInfo = ServerService::getServer($request->input('node_id'), $normalizedNodeType);
        }
        if (!$serverInfo) {
            throw new ApiException('Server does not exist');
        }

        $request->attributes->set('node_info', $serverInfo);

        return $next($request);
    }
}
