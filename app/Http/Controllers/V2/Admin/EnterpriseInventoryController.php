<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\EnterpriseInventoryAlert;
use App\Models\EnterpriseInventoryConfig;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryLog;
use App\Models\EnterpriseInventoryNode;
use App\Models\EnterpriseInventoryRule;
use App\Models\EnterpriseOrderIntent;
use App\Models\EnterprisePurpose;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\Enterprise\EnterpriseAssignmentService;
use App\Services\Enterprise\EnterpriseBlueprintEvaluator;
use App\Services\Enterprise\EnterpriseInventoryHealthService;
use App\Services\Enterprise\EnterpriseKitBuilderService;
use App\Services\Enterprise\EnterpriseReplenishmentService;
use App\Services\Machine\MachineExclusivityGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * SB-ENT-INV-01 admin surface: enterprise inventory kits, rule stock,
 * blueprints, alerts and the waiting queue. Write operations follow the
 * endpoint module's convention and require confirm=true.
 */
class EnterpriseInventoryController extends Controller
{
    private function requireConfirm(Request $request): bool
    {
        return $request->boolean('confirm');
    }

    public function purposes()
    {
        $evaluator = app(EnterpriseBlueprintEvaluator::class);
        // F-P-05-26: ready-rule counts for all purposes in one grouped
        // query instead of one count query per purpose (N+1).
        $readyCounts = EnterpriseInventoryRule::where('status', EnterpriseInventoryRule::STATUS_READY)
            ->whereNull('kit_id')
            ->selectRaw('purpose_id, COUNT(*) as aggregate')
            ->groupBy('purpose_id')
            ->pluck('aggregate', 'purpose_id');
        $purposes = EnterprisePurpose::with('config')->orderBy('sort')->get()->map(function (EnterprisePurpose $p) use ($evaluator, $readyCounts) {
            $structure = $evaluator->evaluate($p)['structure'];
            return [
                'id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'region' => $p->regionCode(),
                'usage_key' => $p->usageKey(),
                'is_active' => $p->is_active,
                'machine_id' => $p->machine_id,
                'protocol' => $p->protocol,
                'entry_provider' => $p->entry_provider,
                'entry_host' => $p->entry_host,
                'landing_port_base' => $p->landing_port_base,
                'entry_port_base' => $p->entry_port_base,
                'dns_alias_suffix' => $p->dns_alias_suffix,
                'blueprint_complete' => $structure['verdict'] === EnterpriseBlueprintEvaluator::COMPLETE,
                'blueprint_verdict' => $structure['verdict'],
                'blueprint_reasons' => $structure['reasons'],
                'target_level' => $p->config?->target_level ?? EnterpriseInventoryConfig::DEFAULT_TARGET_LEVEL,
                'current_level' => $p->config?->current_level ?? 0,
                'ready_rules' => (int) ($readyCounts[$p->id] ?? 0),
            ];
        });
        return $this->success($purposes);
    }

    public function updateBlueprint(Request $request)
    {
        if (!$this->requireConfirm($request)) {
            return $this->fail([422, 'write operations require confirm=true']);
        }
        $params = $request->validate([
            'purpose_id' => 'required|integer',
            'machine_id' => 'nullable|integer',
            'protocol' => 'nullable|in:vless_reality,vless_tls_ws',
            'entry_provider' => 'nullable|in:csmzzmb,gost,vx',
            'entry_host' => 'nullable|string|max:255',
            'landing_port_base' => 'nullable|integer|min:1|max:65535',
            'entry_port_base' => 'nullable|integer|min:1|max:65535',
            'dns_alias_suffix' => 'nullable|string|max:255',
            'target_level' => 'nullable|integer|min:1|max:50',
        ]);
        $purpose = EnterprisePurpose::find($params['purpose_id']);
        if (!$purpose) {
            return $this->fail([404, 'purpose not found']);
        }
        $machineId = isset($params['machine_id']) ? (int) $params['machine_id'] : null;
        if ($machineId && $machineId !== (int) $purpose->machine_id) {
            $error = MachineExclusivityGuard::errorFor($machineId);
            if ($error !== null) {
                return $this->fail([422, $error]);
            }

            try {
                // F-P-05-24: both branches now run in one transaction
                // under a row lock, and the target_level write joins
                // the same transaction - previously the direct branch
                // wrote the blueprint and the target level in two
                // separate, unlocked writes that could half-apply.
                DB::transaction(function () use ($params, $machineId, $purpose) {
                    ServerMachine::where('id', $machineId)->lockForUpdate()->first();
                    MachineExclusivityGuard::assertNotFulfillmentMachine($machineId, 'enterprise purpose');
                    $lockedPurpose = EnterprisePurpose::lockForUpdate()->findOrFail($purpose->id);
                    $lockedPurpose->fill(collect($params)->except(['purpose_id', 'target_level'])->all());
                    $lockedPurpose->save();
                    if (isset($params['target_level'])) {
                        EnterpriseInventoryConfig::updateOrCreate(
                            ['purpose_id' => $lockedPurpose->id],
                            ['target_level' => $params['target_level']]
                        );
                    }
                });
            } catch (\InvalidArgumentException $e) {
                return $this->fail([422, $e->getMessage()]);
            }
        } else {
            try {
                DB::transaction(function () use ($params, $purpose) {
                    $lockedPurpose = EnterprisePurpose::lockForUpdate()->findOrFail($purpose->id);
                    $lockedPurpose->fill(collect($params)->except(['purpose_id', 'target_level'])->all());
                    $lockedPurpose->save();
                    if (isset($params['target_level'])) {
                        EnterpriseInventoryConfig::updateOrCreate(
                            ['purpose_id' => $lockedPurpose->id],
                            ['target_level' => $params['target_level']]
                        );
                    }
                });
            } catch (\InvalidArgumentException $e) {
                return $this->fail([422, $e->getMessage()]);
            }
        }
        return $this->success(true);
    }

    public function kits(Request $request)
    {
        $kits = EnterpriseInventoryKit::with(['purpose', 'nodes.server', 'group'])
            ->when($request->input('purpose_id'), fn($q) => $q->where('purpose_id', $request->input('purpose_id')))
            ->when($request->input('status'), fn($q) => $q->where('status', $request->input('status')))
            ->orderByDesc('id')
            // F-P-05-26: bounded like alerts()/intents() (limit 200
            // there); kits carry eager-loaded relations, cap at 500.
            ->limit(500)
            ->get()
            ->map(fn(EnterpriseInventoryKit $kit) => $this->presentKit($kit));
        return $this->success($kits);
    }

    public function kit(Request $request)
    {
        $kit = EnterpriseInventoryKit::with(['purpose', 'nodes.server', 'group', 'rules'])
            ->find($request->input('id'));
        if (!$kit) {
            return $this->fail([404, 'kit not found']);
        }
        $data = $this->presentKit($kit);
        $data['rules'] = $kit->rules;
        $data['logs'] = EnterpriseInventoryLog::where('kit_id', $kit->id)
            ->orderByDesc('id')
            ->limit(100)
            ->get();
        return $this->success($data);
    }

    /**
     * NODE-SPLIT (2026-11-29): enterprise lines as a flat, line-level
     * view — one row per inventory node (server), with its kit, SKU and
     * purchasing user. The classification truth is the inventory-node
     * registry itself: a server is an enterprise line iff it has a row
     * in suzu_enterprise_inventory_nodes. The buyer truth is the kit's
     * current_user_id (set only by the assignment flow); kits without
     * one are unassigned stock. Read-only; filters: buyer (user id or
     * the literal "unassigned"), purpose_id, status (kit status).
     */
    public function lines(Request $request)
    {
        $buyer = $request->input('buyer');
        $kits = EnterpriseInventoryKit::with(['purpose', 'nodes.server'])
            ->whereHas('nodes')
            ->when($request->input('purpose_id'), fn($q) => $q->where('purpose_id', $request->input('purpose_id')))
            ->when($request->input('status'), fn($q) => $q->where('status', $request->input('status')))
            ->when($buyer === 'unassigned', fn($q) => $q->whereNull('current_user_id'))
            ->when(is_numeric($buyer), fn($q) => $q->where('current_user_id', (int) $buyer))
            ->orderBy('id')
            ->get();
        $users = User::whereIn('id', $kits->pluck('current_user_id')->filter()->unique())
            ->get(['id', 'email'])
            ->keyBy('id');
        $lines = [];
        foreach ($kits as $kit) {
            $nodes = $kit->nodes->sortBy(fn($n) => $n->node_role === EnterpriseInventoryNode::ROLE_PRIMARY ? 0 : 1);
            foreach ($nodes as $node) {
                // Orphan registry rows (server deleted) are not lines;
                // they are excluded here and from the counts below,
                // and lineIds() fails loudly on them (GPT M-05).
                if (!$node->server) continue;
                $lines[] = [
                    'server_id' => $node->server_id,
                    'name' => $node->server?->name,
                    'type' => $node->server?->type,
                    'role' => $node->node_role,
                    'port' => $node->port,
                    'landing_port' => $node->landing_port,
                    'dns_alias' => $node->dns_alias,
                    'kit_id' => $kit->id,
                    'kit_status' => $kit->status,
                    'kit_sequence' => $kit->sequence,
                    'purpose_id' => $kit->purpose_id,
                    'purpose_name' => $kit->purpose?->name,
                    'buyer' => $kit->current_user_id ? [
                        'id' => $kit->current_user_id,
                        'email' => $users->get($kit->current_user_id)?->email,
                    ] : null,
                    'order_id' => $kit->current_order_id,
                    'assigned_at' => $kit->assigned_at?->toDateTimeString(),
                ];
            }
        }
        $totalLines = EnterpriseInventoryNode::whereHas('server')->count();
        $assignedLines = EnterpriseInventoryNode::whereHas('server')->whereHas(
            'kit',
            fn($q) => $q->whereNotNull('current_user_id')
        )->count();
        return $this->success([
            'counts' => [
                'total' => $totalLines,
                'assigned' => $assignedLines,
                'unassigned' => $totalLines - $assignedLines,
                'filtered' => count($lines),
            ],
            'lines' => $lines,
        ]);
    }

    /**
     * NODE-SPLIT: distinct purchasing users for the buyer filter, with
     * kit/line counts, plus the unassigned remainder. Derived from the
     * same current_user_id truth as lines().
     */
    public function lineBuyers()
    {
        $kitCounts = EnterpriseInventoryKit::whereNotNull('current_user_id')
            ->selectRaw('current_user_id, count(*) as kits')
            ->groupBy('current_user_id')
            ->pluck('kits', 'current_user_id');
        $lineCounts = EnterpriseInventoryNode::query()
            ->join('suzu_enterprise_inventory_kits as k', 'k.id', '=', 'suzu_enterprise_inventory_nodes.kit_id')
            ->join('v2_server as s', 's.id', '=', 'suzu_enterprise_inventory_nodes.server_id')
            ->whereNotNull('k.current_user_id')
            ->selectRaw('k.current_user_id, count(*) as c')
            ->groupBy('k.current_user_id')
            ->pluck('c', 'k.current_user_id');
        $users = User::whereIn('id', $kitCounts->keys())->get(['id', 'email'])->keyBy('id');
        $buyers = $kitCounts->map(fn($kits, $userId) => [
            'user_id' => (int) $userId,
            'email' => $users->get($userId)?->email,
            'kits' => (int) $kits,
            'lines' => (int) ($lineCounts[$userId] ?? 0),
        ])->values();
        $totalLines = EnterpriseInventoryNode::whereHas('server')->count();
        $assignedLines = (int) $lineCounts->sum();
        return $this->success([
            'buyers' => $buyers,
            'unassigned_lines' => $totalLines - $assignedLines,
            'total_lines' => $totalLines,
        ]);
    }

    /**
     * NODE-SPLIT: the enterprise server-id set plus the three-way
     * count reconciliation (enterprise / ordinary / total) against the
     * live server table. Consumed by the admin-ext tab injection on
     * the native node-manage page; the injection cross-checks these
     * counts against the rendered rows before it dares to filter.
     */
    public function lineIds()
    {
        $rawIds = EnterpriseInventoryNode::pluck('server_id')->map(fn($i) => (int) $i)->values();
        $ids = $rawIds->unique()->values();
        // GPT M-05: the registry must bind each live server at most
        // once and must not point at deleted servers. Either anomaly
        // makes every derived count untrustworthy, so fail loudly
        // (the tab injection treats a failed payload as no data and
        // stays un-injected) instead of silently mis-counting.
        if ($ids->count() !== $rawIds->count()) {
            return $this->fail([500, 'enterprise inventory registry has duplicate server bindings']);
        }
        if (Server::whereIn('id', $ids)->count() !== $ids->count()) {
            return $this->fail([500, 'enterprise inventory registry references missing servers']);
        }
        $total = Server::count();
        return $this->success([
            'enterprise_server_ids' => $ids,
            'counts' => [
                'enterprise' => $ids->count(),
                'ordinary' => $total - $ids->count(),
                'total' => $total,
            ],
        ]);
    }

    private function presentKit(EnterpriseInventoryKit $kit): array
    {
        $nodes = $kit->nodes->map(function ($node) {
            return [
                'id' => $node->id,
                'server_id' => $node->server_id,
                'role' => $node->node_role,
                'name' => $node->server?->name,
                'port' => $node->port,
                'landing_port' => $node->landing_port,
                'dns_alias' => $node->dns_alias,
            ];
        })->values();
        return [
            'id' => $kit->id,
            'purpose_id' => $kit->purpose_id,
            'purpose_code' => $kit->purpose?->code,
            'purpose_name' => $kit->purpose?->name,
            'stock_group_id' => $kit->stock_group_id,
            'group_name' => $kit->group?->name,
            'sequence' => $kit->sequence,
            'status' => $kit->status,
            'nodes' => $nodes,
            'dns_alias' => $kit->nodes->first()?->dns_alias,
            'current_user_id' => $kit->current_user_id,
            'current_order_id' => $kit->current_order_id,
            'last_probe_at' => $kit->last_probe_at?->toDateTimeString(),
            'last_full_probe_at' => $kit->last_full_probe_at?->toDateTimeString(),
            'health_fail_count' => $kit->health_fail_count,
            'created_at' => $kit->created_at?->toDateTimeString(),
        ];
    }

    public function build(Request $request, EnterpriseReplenishmentService $replenishment)
    {
        if (!$this->requireConfirm($request)) {
            return $this->fail([422, 'write operations require confirm=true']);
        }
        $purpose = EnterprisePurpose::find($request->input('purpose_id'));
        if (!$purpose) {
            return $this->fail([404, 'purpose not found']);
        }
        $kit = $replenishment->replenishIfNeeded($purpose);
        return $this->success($kit ? $this->presentKit($kit->load(['purpose', 'nodes.server', 'group'])) : null);
    }

    public function confirmRules(Request $request, EnterpriseKitBuilderService $builder)
    {
        if (!$this->requireConfirm($request)) {
            return $this->fail([422, 'write operations require confirm=true']);
        }
        $params = $request->validate([
            'kit_id' => 'required|integer',
            'rule_ids' => 'required|array|size:2',
            'rule_ids.*' => 'integer',
        ]);
        $kit = EnterpriseInventoryKit::find($params['kit_id']);
        if (!$kit) {
            return $this->fail([404, 'kit not found']);
        }
        try {
            $kit = $builder->attachRules($kit, $params['rule_ids']);
        } catch (\Throwable $e) {
            return $this->fail([422, $e->getMessage()]);
        }
        return $this->success($this->presentKit($kit->load(['purpose', 'nodes.server', 'group'])));
    }

    public function registerRule(Request $request, \App\Services\Enterprise\EnterpriseCapacityService $capacity)
    {
        if (!$this->requireConfirm($request)) {
            return $this->fail([422, 'write operations require confirm=true']);
        }
        $params = $request->validate([
            'purpose_id' => 'required|integer',
            'provider' => 'required|in:csmzzmb,gost,vx,relay',
            'public_entry_port' => 'required|integer|min:1|max:65535',
            'target_ip' => 'required|ip',
            'target_port' => 'required|integer|min:1|max:65535',
            'provider_rule_ref' => 'nullable|string|max:255',
            'node_role' => 'nullable|in:primary,backup',
        ]);
        // Capacity guardrail (D06 §6.3): legacy-provider registrations stop at the
        // stop threshold; the warn threshold raises its alert via evaluate().
        if ($params['provider'] === EnterprisePurpose::PROVIDER_CSMZZMB) {
            try {
                $capacity->assertCanRegister();
            } catch (\Throwable $e) {
                return $this->fail([422, $e->getMessage()]);
            }
        }
        // Uniqueness follows the DB index (provider, public_entry_port,
        // node_role) since ENT-R2: primary and backup of one kit share an
        // ingress port number on two different relay machines.
        $exists = EnterpriseInventoryRule::where('provider', $params['provider'])
            ->where('public_entry_port', $params['public_entry_port'])
            ->where('node_role', $params['node_role'] ?? null)
            ->exists();
        if ($exists) {
            return $this->fail([422, 'a rule for this provider + entry port + role already exists']);
        }
        // F-P-05-25: the exists() pre-check is racy; a concurrent
        // insert that loses the race hits the DB unique index - map
        // that QueryException to the same 422 business response
        // instead of an unhandled 500.
        try {
            $rule = EnterpriseInventoryRule::create([
                ...$params,
                'status' => EnterpriseInventoryRule::STATUS_READY,
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            return $this->fail([422, 'a rule for this provider + entry port + role already exists']);
        }
        if ($params['provider'] === EnterprisePurpose::PROVIDER_CSMZZMB) {
            $capacity->evaluate();
        }
        return $this->success($rule);
    }

    public function rules(Request $request)
    {
        $rules = EnterpriseInventoryRule::query()
            ->when($request->input('purpose_id'), fn($q) => $q->where('purpose_id', $request->input('purpose_id')))
            ->when($request->input('status'), fn($q) => $q->where('status', $request->input('status')))
            ->orderBy('id')
            // F-P-05-26: bounded response (see kits()).
            ->limit(500)
            ->get();
        return $this->success($rules);
    }

    public function verify(Request $request, EnterpriseInventoryHealthService $health)
    {
        if (!$this->requireConfirm($request)) {
            return $this->fail([422, 'write operations require confirm=true']);
        }
        $kit = EnterpriseInventoryKit::find($request->input('kit_id'));
        if (!$kit) {
            return $this->fail([404, 'kit not found']);
        }
        $mode = $request->input('mode') === 'light' ? 'light' : 'full';
        return $this->success($health->verifyKit($kit, $mode));
    }

    public function rebuild(Request $request, EnterpriseKitBuilderService $builder)
    {
        if (!$this->requireConfirm($request)) {
            return $this->fail([422, 'write operations require confirm=true']);
        }
        $kit = EnterpriseInventoryKit::find($request->input('kit_id'));
        if (!$kit) {
            return $this->fail([404, 'kit not found']);
        }
        try {
            $kit = $builder->rebuildKit($kit);
        } catch (\Throwable $e) {
            return $this->fail([422, $e->getMessage()]);
        }
        return $this->success($this->presentKit($kit->load(['purpose', 'nodes.server', 'group'])));
    }

    public function revoke(Request $request, EnterpriseAssignmentService $assignment)
    {
        if (!$this->requireConfirm($request)) {
            return $this->fail([422, 'write operations require confirm=true']);
        }
        $kit = EnterpriseInventoryKit::find($request->input('kit_id'));
        if (!$kit) {
            return $this->fail([404, 'kit not found']);
        }
        try {
            $assignment->revokeAssignment($kit, $request->user()?->id);
        } catch (\Throwable $e) {
            return $this->fail([422, $e->getMessage()]);
        }
        return $this->success(true);
    }

    public function registerLegacy(Request $request, EnterpriseAssignmentService $assignment)
    {
        if (!$this->requireConfirm($request)) {
            return $this->fail([422, 'write operations require confirm=true']);
        }
        $params = $request->validate([
            'user_id' => 'required|integer',
            'purpose_id' => 'required|integer',
            'group_id' => 'required|integer',
            'server_ids' => 'required|array|size:2',
            'server_ids.*' => 'integer',
        ]);
        $user = User::find($params['user_id']);
        $purpose = EnterprisePurpose::find($params['purpose_id']);
        if (!$user || !$purpose) {
            return $this->fail([404, 'user or purpose not found']);
        }
        try {
            $kit = $assignment->registerLegacy($user, $purpose, $params['group_id'], $params['server_ids']);
        } catch (\Throwable $e) {
            return $this->fail([422, $e->getMessage()]);
        }
        return $this->success($this->presentKit($kit->load(['purpose', 'nodes.server', 'group'])));
    }

    public function alerts(Request $request)
    {
        $alerts = EnterpriseInventoryAlert::query()
            ->when($request->input('status'), fn($q) => $q->where('status', $request->input('status')))
            ->orderByDesc('id')
            ->limit(200)
            ->get();
        return $this->success($alerts);
    }

    public function ackAlert(Request $request)
    {
        if (!$this->requireConfirm($request)) {
            return $this->fail([422, 'write operations require confirm=true']);
        }
        $alert = EnterpriseInventoryAlert::find($request->input('id'));
        if (!$alert) {
            return $this->fail([404, 'alert not found']);
        }
        // F-P-05-27: parse with boolean() - the raw input treats the
        // string 'false' as truthy and would wrongly resolve alerts.
        $resolve = $request->boolean('resolve');
        $alert->status = $resolve
            ? EnterpriseInventoryAlert::STATUS_RESOLVED
            : EnterpriseInventoryAlert::STATUS_ACKED;
        if ($resolve) {
            $alert->resolved_at = now();
        }
        $alert->save();
        return $this->success(true);
    }

    public function intents(Request $request)
    {
        $intents = EnterpriseOrderIntent::with(['purpose', 'user:id,email'])
            ->when($request->input('status'), fn($q) => $q->where('status', $request->input('status')))
            ->orderByDesc('id')
            ->limit(200)
            ->get();
        return $this->success($intents);
    }
}
