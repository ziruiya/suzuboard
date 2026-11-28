<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerMachineLoadHistory;
use App\Services\MachineAuthEpoch;
use App\Services\NodeSyncService;
use App\Services\Relay\MachineRoleService;
use App\Services\Relay\RelayValidationException;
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
            try {
                $machine = isset($params['role'])
                    ? DB::transaction(function () use ($params, $update, $request) {
                        $machine = MachineAuthEpoch::update((int) $params['id'], $update);
                        return $this->applyRequestedRole($request, $machine, $params['role']);
                    })
                    : MachineAuthEpoch::update((int) $params['id'], $update);
            } catch (RelayValidationException $e) {
                return $this->fail([422, $e->getMessage()]);
            }
            if (array_key_exists('public_address', $params)) {
                try {
                    // R11: follower republish outcomes are surfaced, not
                    // swallowed — a follower that failed keeps its old
                    // published config and is named in the response.
                    $report = app(MachineRoleService::class)->setPublicAddressWithReport(
                        $machine, $params['public_address'], 'admin', $request->user()?->id
                    );
                } catch (RelayValidationException $e) {
                    return $this->fail([422, $e->getMessage()]);
                }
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
        }

        return $this->success([
            'id' => $machine->id,
            'token' => $machine->token,
            'install_command' => $this->buildInstallCommand($request, $machine),
        ]);
    }

    private function applyRequestedRole(Request $request, ServerMachine $machine, string $role): ServerMachine
    {
        if ($machine->role === $role) {
            return $machine;
        }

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
            $roles->setRole($machine, $params['role'], 'admin', $request->user()?->id);
        } catch (RelayValidationException $e) {
            return $this->fail([422, $e->getMessage()]);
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

        return $this->success(['token' => $token]);
    }

    /**
     * 获取机器 Token（仅展示一次，用于首次配置）
     */
    public function getToken(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer|exists:v2_server_machine,id',
        ]);

        $machine = ServerMachine::find($params['id']);

        return $this->success(['token' => $machine->token]);
    }

    /**
     * 获取机器模式一键安装命令
     */
    public function installCommand(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer|exists:v2_server_machine,id',
        ]);

        $machine = ServerMachine::find($params['id']);

        return $this->success([
            'command' => $this->buildInstallCommand($request, $machine),
        ]);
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

        // Detach nodes first (sets machine_id = null), then delete and notify
        Server::where('machine_id', $machineId)->update(['machine_id' => null]);
        $machine->delete();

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
        $installerUrl = 'https://raw.githubusercontent.com/cedar2025/xboard-node/dev/install.sh';

        return sprintf(
            'curl -fsSL %s | sudo bash -s -- --mode machine --panel %s --token %s --machine-id %d',
            $installerUrl,
            escapeshellarg($panelUrl),
            escapeshellarg($machine->token),
            $machine->id
        );
    }
}
