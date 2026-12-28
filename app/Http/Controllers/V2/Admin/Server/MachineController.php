<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerMachineLoadHistory;
use App\Services\MachineAuthEpoch;
use App\Services\Machine\MachineRevealService;
use App\Services\NodeSyncService;
use App\Services\Relay\MachineRoleService;
use App\Services\Relay\RelayValidationException;
use App\Services\Shard\EnterpriseDependencyException;
use App\Services\Shard\ShardEnterpriseGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

class MachineController extends Controller
{
    /**
     * 获取机器列表（附带关联节点数）
     */
    public function fetch(Request $request)
    {
        $machines = ServerMachine::withCount('servers')
            ->orderBy('id')
            ->get()
            ->map(function (ServerMachine $machine) {
                return [
                    'id' => $machine->id,
                    'name' => $machine->name,
                    'role' => $machine->role,
                    'public_address' => $machine->public_address,
                    'notes' => $machine->notes,
                    'is_active' => $machine->is_active,
                    'last_seen_at' => $machine->last_seen_at,
                    'load_status' => $machine->load_status,
                    'servers_count' => $machine->servers_count,
                    'created_at' => $machine->created_at,
                    'updated_at' => $machine->updated_at,
                ];
            });

        return $this->success($machines);
    }

    /**
     * 创建 / 更新机器
     */
    public function save(Request $request)
    {
        $params = $request->validate([
            'id' => 'nullable|integer|exists:v2_server_machine,id',
            'name' => 'required|string|max:255',
            'notes' => 'nullable|string',
            'is_active' => 'nullable|boolean',
            'public_address' => 'nullable|string|max:255',
            'role' => 'sometimes|string|in:landing,relay',
        ]);

        if (!empty($params['id'])) {
            $update = ['name' => $params['name']];
            if (array_key_exists('notes', $params)) {
                $update['notes'] = $params['notes'];
            }
            if (array_key_exists('is_active', $params)) {
                $update['is_active'] = $params['is_active'];
            }
            // Shard B4 (design §8.2): disabling a machine that still
            // carries enterprise dependencies is refused, with the
            // dependency list, before anything is written.
            if (array_key_exists('is_active', $params) && !$params['is_active']) {
                $machine = ServerMachine::find((int) $params['id']);
                if ($machine && $machine->is_active) {
                    try {
                        app(ShardEnterpriseGuard::class)->assertMachineOperationAllowed(
                            $machine, ShardEnterpriseGuard::OP_DISABLE);
                    } catch (EnterpriseDependencyException $e) {
                        return $this->fail([422, $e->getMessage()], ['dependencies' => $e->dependencies]);
                    }
                }
            }
            // F-P-07-36: the field update and the public_address change
            // now run in ONE transaction. Previously name/notes/is_active
            // (and role) were committed first and an address validation
            // or precheck failure returned 422 with the machine already
            // half-updated; a failure anywhere now rolls back everything.
            $report = null;
            try {
                $machine = DB::transaction(function () use ($params, $update, $request, &$report) {
                    $machine = MachineAuthEpoch::update((int) $params['id'], $update);
                    if (isset($params['role'])) {
                        $machine = $this->applyRequestedRole($request, $machine, $params['role']);
                    }
                    if (array_key_exists('public_address', $params)) {
                        // R11: follower republish outcomes are surfaced, not
                        // swallowed — a follower that failed keeps its old
                        // published config and is named in the response.
                        $report = app(MachineRoleService::class)->setPublicAddressWithReport(
                            $machine, $params['public_address'], 'admin', $request->user()?->id
                        );
                    }
                    return $machine;
                });
            } catch (RelayValidationException $e) {
                return $this->fail([422, $e->getMessage()]);
            } catch (EnterpriseDependencyException $e) {
                return $this->fail([422, $e->getMessage()], ['dependencies' => $e->dependencies]);
            }
            if ($report !== null) {
                $failed = array_values(array_filter(
                    $report['followers'],
                    fn($f) => $f['status'] !== 'published'
                ));
                if ($failed) {
                    return $this->success(['follower_failures' => $failed]);
                }
            }
            return $this->success(true);
        }

        $attributes = [
            'name' => $params['name'],
            'notes' => $params['notes'] ?? null,
            'is_active' => $params['is_active'] ?? true,
            'public_address' => $params['public_address'] ?? null,
            'token' => ServerMachine::generateToken(),
        ];
        try {
            $machine = ($params['role'] ?? null) === ServerMachine::ROLE_RELAY
                ? DB::transaction(fn () => $this->applyRequestedRole($request, ServerMachine::create($attributes), $params['role']))
                : ServerMachine::create($attributes);
        } catch (RelayValidationException $e) {
            return $this->fail([422, $e->getMessage()]);
        } catch (EnterpriseDependencyException $e) {
            return $this->fail([422, $e->getMessage()], ['dependencies' => $e->dependencies]);
        }

        // F-P-06-33 convergence batch (condition 5): the creation
        // response no longer carries the credential in plaintext. The
        // one-time display at creation time goes through the reveal
        // channel: a single-use 60-second ticket (purpose "created")
        // that only the issuing admin can redeem, behind the
        // machine.reveal permission gate, audit-logged at redemption.
        return $this->success([
            'id' => $machine->id,
            'reveal_ticket' => app(MachineRevealService::class)->issue(
                (int) $request->user()?->id, $machine, MachineRevealService::PURPOSE_CREATED
            ),
            'reveal_expires_in' => MachineRevealService::TICKET_TTL_SECONDS,
        ]);
    }

    private function applyRequestedRole(Request $request, ServerMachine $machine, string $role): ServerMachine
    {
        if ($machine->role === $role) {
            return $machine;
        }

        // Shard B4 (design §8.2): a role change on an enterprise-
        // carrying machine is a topology change on live enterprise
        // service — refused with the dependency list.
        app(ShardEnterpriseGuard::class)->assertMachineOperationAllowed(
            $machine, ShardEnterpriseGuard::OP_ROLE_CHANGE);

        return app(MachineRoleService::class)->setRole($machine, $role, 'admin', $request->user()?->id);
    }

    /**
     * 设置机器角色（落地机 / 中转机，二选一）。角色变更只走守卫路径：
     * 有存量节点/规则时拒绝并给出清理路径，绝不静默连带处理。
     */
    public function setRole(Request $request, MachineRoleService $roles)
    {
        $params = $request->validate([
            'id' => 'required|integer|exists:v2_server_machine,id',
            'role' => 'required|string|in:landing,relay',
        ]);

        $machine = ServerMachine::find($params['id']);
        try {
            // Shard B4 (design §8.2): role change on an enterprise-
            // carrying machine is refused with the dependency list.
            if ($machine->role !== $params['role']) {
                app(ShardEnterpriseGuard::class)->assertMachineOperationAllowed(
                    $machine, ShardEnterpriseGuard::OP_ROLE_CHANGE);
            }
            $roles->setRole($machine, $params['role'], 'admin', $request->user()?->id);
        } catch (RelayValidationException $e) {
            return $this->fail([422, $e->getMessage()]);
        } catch (EnterpriseDependencyException $e) {
            return $this->fail([422, $e->getMessage()], ['dependencies' => $e->dependencies]);
        }
        return $this->success(true);
    }

    /**
     * 重置机器 Token
     */
    public function resetToken(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer|exists:v2_server_machine,id',
        ]);

        $token = ServerMachine::generateToken();
        MachineAuthEpoch::update((int) $params['id'], ['token' => $token]);

        // F-P-07-34: token ROTATION is at least as sensitive as the
        // token read that getToken() already audits (FIX-P11); log it
        // with the same shape (never the token value itself).
        \Illuminate\Support\Facades\Log::info('machine.token.reset', [
            'machine_id' => (int) $params['id'],
            'admin_id' => $request->user()?->id,
        ]);

        // F-P-06-33 convergence batch (condition 5): the rotated
        // token is not returned in plaintext either. The admin
        // displays it once by redeeming this single-use ticket
        // (purpose "rotated") through the reveal channel.
        $machine = ServerMachine::find((int) $params['id']);
        return $this->success([
            'reveal_ticket' => app(MachineRevealService::class)->issue(
                (int) $request->user()?->id, $machine, MachineRevealService::PURPOSE_ROTATED
            ),
            'reveal_expires_in' => MachineRevealService::TICKET_TTL_SECONDS,
        ]);
    }

    /**
     * F-P-06-33 (wave7 T2B reveal batch, convergence batch): the
     * dedicated reveal channel is now the ONLY disclosure path for
     * machine credentials. These endpoints sit behind the independent
     * machine.reveal permission gate (MachineRevealGate allowlist,
     * condition 4) and never return plaintext themselves: with
     * confirm=true they grant a single-use, 60-second reveal ticket
     * (MachineRevealService — the strictest short-TTL in the codebase,
     * condition 4), and redeemReveal produces the plaintext exactly
     * once. Grants and redemptions are audit-logged with the acting
     * admin. The legacy getToken / installCommand reads are deleted
     * in this batch; the admin SPA and the blade fulfilment page
     * consume this channel.
     */
    public function revealToken(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer|exists:v2_server_machine,id',
            'confirm' => 'required|boolean|accepted',
        ]);

        $machine = ServerMachine::find($params['id']);

        return $this->success([
            'reveal_ticket' => app(MachineRevealService::class)->issue(
                (int) $request->user()?->id, $machine, MachineRevealService::PURPOSE_TOKEN
            ),
            'expires_in' => MachineRevealService::TICKET_TTL_SECONDS,
        ]);
    }

    public function revealInstallCommand(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer|exists:v2_server_machine,id',
            'confirm' => 'required|boolean|accepted',
        ]);

        $machine = ServerMachine::find($params['id']);

        return $this->success([
            'reveal_ticket' => app(MachineRevealService::class)->issue(
                (int) $request->user()?->id, $machine, MachineRevealService::PURPOSE_INSTALL_COMMAND
            ),
            'expires_in' => MachineRevealService::TICKET_TTL_SECONDS,
        ]);
    }

    /**
     * Redeem a reveal ticket exactly once and produce the credential
     * payload for its purpose. Behind the machine.reveal gate like the
     * grant endpoints; the redemption is audit-logged (ids + purpose
     * only, never the credential itself).
     */
    public function redeemReveal(Request $request)
    {
        $params = $request->validate([
            'ticket' => 'required|string',
        ]);

        $redeemed = app(MachineRevealService::class)->redeem(
            (int) $request->user()?->id, (string) $params['ticket']
        );
        if (!$redeemed) {
            return $this->fail([410, 'Reveal ticket expired or already used']);
        }

        $machine = $redeemed['machine'];
        $purpose = $redeemed['purpose'];

        \Illuminate\Support\Facades\Log::info(
            $purpose === MachineRevealService::PURPOSE_INSTALL_COMMAND
                ? 'machine.install_command.revealed'
                : 'machine.token.revealed',
            [
                'machine_id' => (int) $machine->id,
                'admin_id' => $request->user()?->id,
                'purpose' => $purpose,
            ]
        );

        return $this->success(match ($purpose) {
            MachineRevealService::PURPOSE_INSTALL_COMMAND => [
                'command' => $this->buildInstallCommand($request, $machine),
            ],
            MachineRevealService::PURPOSE_CREATED => [
                'token' => $machine->token,
                'install_command' => $this->buildInstallCommand($request, $machine),
            ],
            default => ['token' => $machine->token],
        });
    }

    /**
     * 删除机器（自动解除关联节点）
     */
    public function drop(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer|exists:v2_server_machine,id',
        ]);

        $machine = ServerMachine::find($params['id']);
        $machineId = $machine->id;

        // Shard B4 (design §8.2): deleting (retiring) a machine that
        // still carries enterprise dependencies is refused, with the
        // dependency list, before any node is detached.
        try {
            app(ShardEnterpriseGuard::class)->assertMachineOperationAllowed(
                $machine, ShardEnterpriseGuard::OP_RETIRE);
        } catch (EnterpriseDependencyException $e) {
            return $this->fail([422, $e->getMessage()], ['dependencies' => $e->dependencies]);
        }

        // F-P-07-37: detach + delete in ONE transaction — a failure
        // midway used to leave nodes detached but the machine alive
        // (or the reverse) for manual cleanup. The WS notify stays
        // after the transaction, i.e. post-commit.
        DB::transaction(function () use ($machine, $machineId) {
            Server::where('machine_id', $machineId)->update(['machine_id' => null]);
            $machine->delete();
        });

        // Notify with empty node list so WS process cleans up registry
        NodeSyncService::notifyMachineNodesChanged($machineId);

        return $this->success(true);
    }

    /**
     * 获取机器下的节点列表
     */
    public function nodes(Request $request)
    {
        $params = $request->validate([
            'machine_id' => 'required|integer|exists:v2_server_machine,id',
        ]);

        $nodes = Server::where('machine_id', $params['machine_id'])
            ->orderBy('sort')
            ->get(['id', 'name', 'type', 'host', 'port', 'show', 'enabled', 'sort']);

        return $this->success($nodes);
    }

    /**
     * 获取机器负载历史
     */
    public function history(Request $request)
    {
        $params = $request->validate([
            'machine_id' => 'required|integer|exists:v2_server_machine,id',
            'limit' => 'nullable|integer|min:10|max:1440',
            'range_hours' => 'nullable|integer|min:1|max:24',
        ]);

        $query = ServerMachineLoadHistory::query()
            ->where('machine_id', $params['machine_id']);

        if (!empty($params['range_hours'])) {
            $query->where('recorded_at', '>=', now()->subHours((int) $params['range_hours'])->timestamp);
        }

        $limit = (int) ($params['limit'] ?? 60);

        $history = $query
            ->orderByDesc('recorded_at')
            ->limit($limit)
            ->get([
                'cpu',
                'mem_total',
                'mem_used',
                'disk_total',
                'disk_used',
                'net_in_speed',
                'net_out_speed',
                'recorded_at',
            ])
            ->reverse()
            ->values();

        return $this->success($history);
    }

    private function buildInstallCommand(Request $request, ServerMachine $machine): string
    {
        $panelUrl = rtrim((string) (admin_setting('app_url') ?: $request->getSchemeAndHttpHost()), '/');
        // Reviewed node-agent tree (config/machine_installer.php, DB-13-X).
        // Never resolve a branch or accept a remote checksum.
        $commit = (string) config('machine_installer.commit');
        $digest = (string) config('machine_installer.sha256');
        if (!preg_match('/^[a-f0-9]{40}$/D', $commit) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
            throw new \RuntimeException('Missing installer pin');
        }

        // Download, verify and execute the same private file under one privilege boundary.
        // F-P-24-11: the machine token travels in the XBOARD_NODE_TOKEN
        // environment variable, never as a --token argv element (same
        // channel as MachineNodeProvisioner::installCommand). Residual:
        // the pasted one-liner still contains the token as the env
        // assignment, so the admin's own shell history sees it. The
        // pinned installer reads XBOARD_NODE_TOKEN (pin 8de543c,
        // config/machine_installer.php); installers older than that pin
        // must not be combined with this command form.
        $install = <<<'BASH'
set -eu
dir=$(mktemp -d)
trap 'rm -rf -- "$dir"' EXIT
curl -q -fsS --proto '=https' "$1" -o "$dir/install.sh"
cd "$dir"
printf '%s  install.sh\n' "$2" | sha256sum --check --status -
shift 2
bash ./install.sh "$@"
BASH;
        return sprintf(
            'sudo env XBOARD_NODE_TOKEN=%s bash -c %s -- %s %s --mode machine --panel %s --machine-id %d',
            escapeshellarg($machine->token),
            escapeshellarg($install),
            escapeshellarg((string) config('machine_installer.url')),
            escapeshellarg($digest),
            escapeshellarg($panelUrl),
            $machine->id
        );
    }
}
