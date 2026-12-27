<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Server as ServerModel;
use App\Services\NodeCredentialService;
use App\Services\ServerService;
use App\Support\AuthTransport;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Legacy server middleware. NOTE (F-P-10-20): despite the former
 * \@deprecated tag, this class is still a LIVE path — Kernel registers
 * it as the 'server' alias and V1 agent routes resolve through it.
 * Do not delete or bypass it without migrating those routes to
 * ServerV2 ('server.v2').
 */
class Server
{
    public function handle(Request $request, Closure $next, ?string $nodeType = null)
    {
        // NODE-AUTH-TRANSPORT-01 (fix A): the node sends the machine
        // token in the X-Machine-Token header while machine_id stays in
        // the body (F-N-24-01). Partial transport carries body fields
        // without a header counterpart through, still cross-checked;
        // verification stays downstream (TokenMatcher + is_active).
        if (!AuthTransport::apply($request, allowPartial: true)) {
            throw new ApiException('Invalid token', 401);
        }

        $machineAuth = $request->headers->has('x-machine-id');
        $rules = [
            'token' => ['string', 'required'],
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
            // D-P1-01 fix1: bind the credential to the node actually
            // resolved for delivery above — the single normalized
            // pipeline (v2node -> null, route-type fallback) — instead
            // of a second, divergent resolution from the raw request
            // input inside the token validation closure. The closure
            // resolved type=v2node to no node, so a V1 agent reporting
            // node_type=v2node failed closed (422) the day its node
            // was issued a per-node credential, and in a code/id
            // collision corner the checked node could differ from the
            // delivered node. The failure shape is unchanged: a
            // ValidationException on the token attribute (HTTP 422,
            // "Invalid token"), raised after final resolution.
            $credentialClass = NodeCredentialService::classify($serverInfo, $request->input('token'));
            if ($credentialClass === 'invalid') {
                throw ValidationException::withMessages([
                    'token' => ['Invalid token'],
                ]);
            }
            // F-C-01-1: UniProxyController::config withholds
            // cert_config.key_content unless this class is node-bound.
            $request->attributes->set('credential_class', $credentialClass);
        }
        if (!$serverInfo) {
            throw new ApiException('Server does not exist');
        }

        $request->attributes->set('node_info', $serverInfo);

        return $next($request);
    }
}
