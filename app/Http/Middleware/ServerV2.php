<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Server as ServerModel;
use App\Models\ServerMachine;
use App\Services\NodeCredentialService;
use App\Services\ServerService;
use App\Support\AuthTransport;
use App\Support\TokenMatcher;
use Closure;
use Illuminate\Http\Request;

/**
 * V2 server middleware: machine-token or server-token auth, no node_type.
 */
class ServerV2
{
    public function handle(Request $request, Closure $next)
    {
        // NODE-AUTH-TRANSPORT-01 (fix A): the node sends the machine
        // token in the X-Machine-Token header while machine_id stays in
        // the body (F-N-24-01). Partial transport carries body fields
        // without a header counterpart through, still cross-checked;
        // verification stays downstream (TokenMatcher + is_active).
        if (!AuthTransport::apply($request, allowPartial: true)) {
            throw new ApiException('Invalid token', 401);
        }

        if ($request->headers->has('x-machine-id') || $request->filled('machine_id')) {
            $this->authenticateByMachine($request);
        } else {
            $this->authenticateByServerToken($request);
        }

        return $next($request);
    }

    private function authenticateByServerToken(Request $request): void
    {
        $isHandshake = $request->is('*/server/handshake') || $request->is('api/v2/server/handshake');

        // D-P1-01: resolve the node first so the credential can be bound
        // to it. The legacy global server_token only authenticates a node
        // that has not been issued a per-node credential yet (dual-accept
        // transition, see NodeCredentialService); an issued node accepts
        // only its own credential.
        $nodeId = $request->input('node_id');
        $serverInfo = ($nodeId === null || $nodeId === '') ? null : ServerService::getServer($nodeId);

        // F-P-10-21: classify the credential exactly once and reuse the
        // result for both validation and the credential_class attribute,
        // so the two can never diverge.
        $credentialClass = ($nodeId === null || $nodeId === '')
            ? null
            : NodeCredentialService::classify($serverInfo, $request->input('token'));

        $request->validate([
            'token' => [
                'string', 'required',
                function ($attribute, $value, $fail) use ($serverInfo, $isHandshake, $credentialClass) {
                    if ($isHandshake && $serverInfo === null) {
                        if (!NodeCredentialService::verifyGlobal($value)
                            || NodeCredentialService::legacyDeadlinePassed()) {
                            $fail("Invalid {$attribute}");
                        }
                        return;
                    }
                    if ($credentialClass === 'invalid') {
                        $fail("Invalid {$attribute}");
                    }
                },
            ],
            'node_id' => $isHandshake ? 'nullable' : 'required',
        ]);

        if ($nodeId === null || $nodeId === '') {
            return;
        }

        if (!$serverInfo) {
            throw new ApiException('Server does not exist');
        }

        $request->attributes->set('node_info', $serverInfo);
        // F-C-01-1: record how this request authenticated so the config
        // response can withhold cert_config.key_content from the legacy
        // global server token (see NodeCredentialService).
        $request->attributes->set('credential_class', $credentialClass);
    }

    public function authenticateByMachine(Request $request): void
    {
        $isHandshake = $request->is('*/server/handshake') || $request->is('api/v2/server/handshake');

        $request->validate([
            'machine_id' => 'required|integer',
            'node_id' => $isHandshake ? 'nullable|integer' : 'required|integer',
        ]);

        $machine = ServerMachine::where('id', $request->input('machine_id'))
            ->first();

        if (!TokenMatcher::matches($machine?->token, $request->input('token'))) {
            throw new ApiException('Machine not found or invalid token', 401);
        }

        if (!$machine->is_active) {
            throw new ApiException('Machine is disabled', 403);
        }

        $nodeId = (int) $request->input('node_id');
        if ($nodeId > 0) {
            $serverInfo = ServerModel::where('id', $nodeId)
                ->where('machine_id', $machine->id)
                ->where('enabled', true)
                ->first();

            // 机器口径：token 与归属（machine_id + enabled）已在上方核验，
            // 库存节点必须能向自家机器的 agent 下发配置与用户（见
            // ServerService::isMachineDeliverable）；严口径只留给全局
            // server_token 通道（authenticateByServerToken）。
            if (!$serverInfo || !ServerService::isMachineDeliverable($serverInfo)) {
                throw new ApiException('Node not found on this machine');
            }

            $request->attributes->set('node_info', $serverInfo);
        }

        $machine->forceFill(['last_seen_at' => now()->timestamp])->saveQuietly();

        $request->attributes->set('machine_info', $machine);
        // F-C-01-1: a machine credential is bound to the nodes it owns.
        $request->attributes->set('credential_class', 'machine');
    }
}
