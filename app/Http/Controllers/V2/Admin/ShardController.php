<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ServerSave;
use App\Models\Order;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerShard;
use App\Models\ShardFulfillmentException;
use App\Models\ShardMove;
use App\Models\User;
use App\Models\UserShardLog;
use App\Services\OrderService;
use App\Services\Shard\EnterpriseDependencyException;
use App\Services\Shard\ShardAdminService;
use App\Services\Shard\ShardAttributionService;
use App\Services\Shard\ShardEnterpriseGuard;
use App\Services\Shard\ShardException;
use App\Services\Shard\ShardLifecycleException;
use App\Services\Shard\ShardLifecycleService;
use App\Services\Shard\ShardMoveExecutor;
use App\Services\Shard\ShardMoveService;
use App\Services\Shard\ShardPhaseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Shard B4 (design §8): admin shard management API.
 *
 * Route prefix: {secure_path}/suzu/shard (AdminRoute). Every write
 * funnels into the B2/B4 service layer — this controller never
 * writes v2_user.shard_id / shard_kind (INV-01), never writes shard
 * status except through ShardLifecycleService, and never writes
 * server/machine assignment except through ShardAdminService, so
 * the UI and a crafted request meet exactly the same rules.
 */
class ShardController extends Controller
{
    public function __construct(
        private ShardAttributionService $attribution,
        private ShardLifecycleService $lifecycle,
        private ShardAdminService $admin,
        private ShardEnterpriseGuard $guard,
        private ShardMoveService $moves,
        private ShardPhaseService $phase,
        private ShardMoveExecutor $executor,
    ) {
    }

    private function actor(Request $request): string
    {
        // R4 (adbf234 disposition): fail closed. The merge-train
        // fixup silently signed user-less direct calls as 'admin:0';
        // a write that cannot name its actor must refuse instead of
        // minting a fake identity for the audit log. HTTP callers sit
        // behind admin auth and always carry a user; internal/direct
        // callers must supply their actor explicitly by resolving a
        // user on the request (the ShardP30FixTest adminRequest form).
        $id = $request->user()?->id;
        if ($id === null) {
            throw new ShardException('actor_required',
                'shard write requires an authenticated admin actor; user-less calls must supply an explicit actor identity');
        }
        return 'admin:' . (int) $id;
    }

    private function shardPayload(ServerShard $shard, int $now, ?array $precomputed = null): array
    {
        // F-P-08-14: list() passes batch aggregates so the payload is
        // O(1) queries per shard instead of 4 counts + metrics each.
        $metrics = $precomputed['metrics'] ?? $this->attribution->shardMetrics((int) $shard->id, $now);
        return [
            'id' => (int) $shard->id,
            'name' => $shard->name,
            'code' => $shard->code,
            'status' => (int) $shard->status,
            'capacity' => $shard->capacity !== null ? (int) $shard->capacity : null,
            'subscribe_hosts' => $shard->subscribe_hosts ?? [],
            'effective_paid' => $metrics['effective_paid'],
            'occupancy' => $metrics['occupancy'],
            'server_count' => $precomputed['server_count'] ?? Server::where('shard_id', $shard->id)->count(),
            'machine_count' => $precomputed['machine_count'] ?? ServerMachine::where('shard_id', $shard->id)->count(),
            'attributed_users' => $precomputed['attributed_users'] ?? User::where('shard_id', $shard->id)->count(),
            'open_exceptions' => $precomputed['open_exceptions'] ?? ShardFulfillmentException::where('state', ShardFulfillmentException::STATE_OPEN)
                ->whereIn('user_id', User::where('shard_id', $shard->id)->select('id'))->count(),
        ];
    }

    public function list(Request $request)
    {
        $now = time();
        $shardRows = ServerShard::orderBy('id')->get();
        $shardIds = $shardRows->pluck('id')->map(fn ($i) => (int) $i)->all();
        $groupCount = fn (string $table, string $column = 'shard_id') => DB::table($table)
            ->whereNotNull($column)->selectRaw("{$column} as k, COUNT(*) as c")
            ->groupBy($column)->pluck('c', 'k');
        $serverCounts = $groupCount('v2_server');
        $machineCounts = $groupCount('v2_server_machine');
        $userCounts = $groupCount('v2_user');
        $exceptionCounts = DB::table('v2_shard_fulfillment_exception as e')
            ->join('v2_user as u', 'u.id', '=', 'e.user_id')
            ->where('e.state', ShardFulfillmentException::STATE_OPEN)
            ->whereNotNull('u.shard_id')
            ->selectRaw('u.shard_id as k, COUNT(*) as c')->groupBy('u.shard_id')->pluck('c', 'k');
        $metricsBatch = $this->attribution->shardMetricsBatch($shardIds, $now);
        $shards = $shardRows
            ->map(fn (ServerShard $s) => $this->shardPayload($s, $now, [
                'metrics' => $metricsBatch[(int) $s->id] ?? ['effective_paid' => 0, 'occupancy' => 0],
                'server_count' => (int) ($serverCounts[$s->id] ?? 0),
                'machine_count' => (int) ($machineCounts[$s->id] ?? 0),
                'attributed_users' => (int) ($userCounts[$s->id] ?? 0),
                'open_exceptions' => (int) ($exceptionCounts[$s->id] ?? 0),
            ]))->all();
        return $this->success([
            'phase' => [
                'activation_state' => $this->phase->activationState(),
                'autosign_enabled' => $this->phase->autosignEnabled(),
                'boundary_enabled' => $this->phase->boundaryEnabled(),
                'move_enabled' => $this->phase->moveEnabled(),
            ],
            'shards' => $shards,
            'open_exceptions_total' => ShardFulfillmentException::where('state', ShardFulfillmentException::STATE_OPEN)->count(),
            'unassigned_servers' => Server::whereNull('shard_id')->count(),
        ]);
    }

    public function detail(Request $request, $id)
    {
        $shard = ServerShard::findOrFail((int) $id);
        $now = time();
        $servers = Server::where('shard_id', $shard->id)->orderBy('sort')->orderBy('id')->get()
            ->map(fn (Server $s) => $this->serverPayload($s))->all();
        $machines = ServerMachine::where('shard_id', $shard->id)->orderBy('id')->get()
            ->map(fn (ServerMachine $m) => $this->machinePayload($m))->all();
        // Assignment candidates: unassigned servers/machines that may
        // legally join a shard (enterprise / agent / staging rows are
        // listed with their block reason instead of an assign action).
        $candidates = Server::whereNull('shard_id')->orderBy('id')->get()
            ->map(fn (Server $s) => $this->serverPayload($s))->all();
        $machineCandidates = ServerMachine::whereNull('shard_id')->orderBy('id')->get()
            ->map(fn (ServerMachine $m) => $this->machinePayload($m))->all();
        return $this->success([
            'shard' => $this->shardPayload($shard, $now),
            'disable_preflight' => $this->lifecycle->disablePreflight((int) $shard->id, $now),
            'servers' => $servers,
            'machines' => $machines,
            'server_candidates' => $candidates,
            'machine_candidates' => $machineCandidates,
        ]);
    }

    private function serverPayload(Server $server): array
    {
        $enterprise = $this->guard->serverCarriesEnterprise($server);
        return [
            'id' => (int) $server->id,
            'name' => $server->name,
            'type' => $server->type,
            'host' => $server->host,
            'port' => $server->port,
            'enabled' => (bool) $server->enabled,
            'show' => (bool) $server->show,
            'machine_id' => $server->machine_id !== null ? (int) $server->machine_id : null,
            'shard_id' => $server->shard_id !== null ? (int) $server->shard_id : null,
            'group_ids' => array_map('intval', $server->group_ids ?? []),
            'carries_enterprise' => $enterprise,
            'enterprise_dependencies' => $enterprise ? $this->guard->serverDependencies($server) : [],
        ];
    }

    private function machinePayload(ServerMachine $machine): array
    {
        $carries = $this->guard->machineCarriesEnterprise($machine);
        return [
            'id' => (int) $machine->id,
            'name' => $machine->name,
            'role' => $machine->role,
            'is_active' => (bool) $machine->is_active,
            'shard_id' => $machine->shard_id !== null ? (int) $machine->shard_id : null,
            'carries_enterprise' => $carries,
            'carries_enterprise_flag' => (int) ($machine->carries_enterprise ?? 0) === 1,
            'enterprise_dependencies' => $carries ? $this->guard->machineDependencies($machine) : [],
            'server_count' => $machine->servers()->count(),
        ];
    }

    public function create(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:128']);
        try {
            $shard = $this->admin->createShard($data['name'], $this->actor($request));
        } catch (\DomainException $e) {
            return $this->fail([422, $e->getMessage()]);
        }
        return $this->success(['shard' => $this->shardPayload($shard, time())]);
    }

    public function update(Request $request, $id)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:128',
            // F-P-08-15: subscribe_hosts must be a host string or an
            // array of host strings at this layer too - arbitrary
            // scalars / nested structures are rejected, not passed
            // through to the service layer unchecked.
            'subscribe_hosts' => ['sometimes', 'nullable', function ($attribute, $value, $fail) {
                if (is_string($value)) {
                    if (strlen($value) > 2000) {
                        $fail('subscribe_hosts is too long');
                    }
                    return;
                }
                if (!is_array($value)) {
                    $fail('subscribe_hosts must be a string or an array of host strings');
                    return;
                }
                foreach ($value as $host) {
                    if (!is_string($host) || strlen($host) > 253) {
                        $fail('subscribe_hosts entries must be host strings (max 253)');
                        return;
                    }
                }
            }],
        ]);
        try {
            $shard = $this->admin->updateShardFields((int) $id, $data, $this->actor($request));
        } catch (\DomainException $e) {
            return $this->fail([422, $e->getMessage()]);
        }
        return $this->success(['shard' => $this->shardPayload($shard, time())]);
    }

    public function capacity(Request $request, $id)
    {
        $data = $request->validate(['capacity' => 'present|nullable|integer|min:0']);
        try {
            $this->attribution->setShardCapacity((int) $id, $data['capacity'], $this->actor($request));
        } catch (ShardException $e) {
            return $this->fail([422, $e->getMessage()], ['reason' => $e->reason]);
        } catch (\DomainException $e) {
            return $this->fail([422, $e->getMessage()]);
        }
        return $this->success(['shard' => $this->shardPayload(ServerShard::findOrFail((int) $id), time())]);
    }

    public function status(Request $request, $id)
    {
        $data = $request->validate(['status' => 'required|integer|in:0,1,2,3']);
        try {
            $this->lifecycle->changeStatus((int) $id, (int) $data['status'], $this->actor($request));
        } catch (ShardLifecycleException $e) {
            return $this->fail([422, $e->getMessage()], ['checks' => $e->checks]);
        } catch (ShardException $e) {
            return $this->fail([422, $e->getMessage()], ['reason' => $e->reason]);
        } catch (\DomainException $e) {
            return $this->fail([422, $e->getMessage()]);
        }
        return $this->success(['shard' => $this->shardPayload(ServerShard::findOrFail((int) $id), time())]);
    }

    public function preflight(Request $request, $id)
    {
        return $this->success([
            'checks' => $this->lifecycle->disablePreflight((int) $id),
            'can_disable' => $this->lifecycle->canDisable((int) $id),
        ]);
    }

    public function audit(Request $request, $id)
    {
        $shardId = (int) $id;
        ServerShard::findOrFail($shardId);
        $rows = UserShardLog::query()
            ->where(fn ($q) => $q->where('from_shard_id', $shardId)->orWhere('to_shard_id', $shardId))
            ->orderByDesc('id')->limit(200)->get();
        $emails = User::whereIn('id', $rows->pluck('user_id')->unique()->all())
            ->pluck('email', 'id');
        return $this->success([
            'items' => $rows->map(fn (UserShardLog $log) => [
                'id' => (int) $log->id,
                'user_id' => (int) $log->user_id,
                'user_email' => $emails[$log->user_id] ?? null,
                'from_shard_id' => $log->from_shard_id !== null ? (int) $log->from_shard_id : null,
                'to_shard_id' => $log->to_shard_id !== null ? (int) $log->to_shard_id : null,
                'from_kind' => (int) $log->from_kind,
                'to_kind' => (int) $log->to_kind,
                'reason' => $log->reason,
                'order_id' => $log->order_id !== null ? (int) $log->order_id : null,
                'actor' => $log->actor,
                'created_at' => (int) $log->created_at,
            ])->all(),
        ]);
    }

    public function assignServer(Request $request, $serverId)
    {
        $data = $request->validate(['shard_id' => 'present|nullable|integer']);
        try {
            $server = $this->admin->assignServerShard((int) $serverId, $data['shard_id'], $this->actor($request));
        } catch (EnterpriseDependencyException $e) {
            return $this->fail([422, $e->getMessage()], ['dependencies' => $e->dependencies]);
        } catch (\DomainException $e) {
            return $this->fail([422, $e->getMessage()]);
        }
        return $this->success(['server' => $this->serverPayload($server)]);
    }

    public function assignMachine(Request $request, $machineId)
    {
        $data = $request->validate(['shard_id' => 'present|nullable|integer']);
        try {
            $machine = $this->admin->assignMachineShard((int) $machineId, $data['shard_id'], $this->actor($request));
        } catch (EnterpriseDependencyException $e) {
            return $this->fail([422, $e->getMessage()], ['dependencies' => $e->dependencies]);
        } catch (\DomainException $e) {
            return $this->fail([422, $e->getMessage()]);
        }
        return $this->success(['machine' => $this->machinePayload($machine)]);
    }

    public function machineCarries(Request $request, $machineId)
    {
        $data = $request->validate(['value' => 'required|boolean']);
        try {
            $machine = $this->admin->setMachineCarriesEnterprise((int) $machineId, (bool) $data['value'], $this->actor($request));
        } catch (EnterpriseDependencyException $e) {
            return $this->fail([422, $e->getMessage()], ['dependencies' => $e->dependencies]);
        } catch (\DomainException $e) {
            return $this->fail([422, $e->getMessage()]);
        }
        return $this->success(['machine' => $this->machinePayload($machine)]);
    }

    /**
     * Create a server inside a shard (design §8.1: 组内新建自动落
     * 本组). The creation itself goes through the EXISTING native
     * save path (ServerSave validation + ManageController::save,
     * including the machine-role gates and the node profile write);
     * this endpoint only forces the shard attribution afterwards.
     * A marker `code` locates the created row deterministically.
     */
    public function createServer(Request $request)
    {
        $shardId = (int) $request->input('shard_id');
        ServerShard::findOrFail($shardId);
        $groupIds = array_map('intval', (array) $request->input('group_ids', []));
        if (array_intersect($groupIds, $this->guard->enterpriseGroupIds()) !== []) {
            return $this->fail([422, '目标节点含企业组: 企业节点 shard_id 必须保持 NULL, 不能在组内新建']);
        }

        $prevMax = (int) (Server::max('id') ?? 0);
        $marker = 'shard-b4-' . Str::random(12);
        $payload = $request->except(['shard_id']);
        $originalCode = $payload['code'] ?? null;
        $payload['code'] = $marker;

        $sub = Request::create('/internal/shard-create-server', 'POST', $payload);
        $sub->setUserResolver(fn () => $request->user());
        $form = ServerSave::createFrom($sub);
        $form->setContainer(app())->setRedirector(app('redirect'));
        try {
            $form->validateResolved();
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'fail',
                'message' => 'validation failed',
                'errors' => $e->errors(),
            ], 422);
        }

        // FIX-P11 (F-P-08-20): creation, code restoration and shard
        // assignment are one atomic operation. Previously a failed
        // assignment left an unassigned node behind; now the whole
        // creation rolls back and the admin can simply retry.
        try {
            $actor = $this->actor($request);
            return \Illuminate\Support\Facades\DB::transaction(function () use ($form, $marker, $prevMax, $originalCode, $shardId, $actor) {
                $response = app(\App\Http\Controllers\V2\Admin\Server\ManageController::class)->save($form);
                $body = method_exists($response, 'getData') ? $response->getData(true) : null;
                if (!is_array($body) || ($body['status'] ?? null) !== 'success') {
                    return $response;
                }

                $server = Server::where('code', $marker)->where('id', '>', $prevMax)->first();
                if (!$server) {
                    throw new \RuntimeException('节点已创建但未能定位新行, 请在节点管理页手动归组');
                }
                $server->code = $originalCode;
                $server->save();
                $this->admin->assignServerShard((int) $server->id, $shardId, $actor);
                return $this->success(['server' => $this->serverPayload($server->refresh())]);
            });
        } catch (\Throwable $e) {
            return $this->fail([422, '节点创建失败（已回滚）: ' . $e->getMessage()]);
        }
    }

    // ---------------------------------------------------------------
    // Fulfilment exception queue (design §8.3)
    // ---------------------------------------------------------------

    private function exceptionPayload(ShardFulfillmentException $e, ?User $user = null, ?Order $order = null): array
    {
        $user ??= User::find($e->user_id);
        $order ??= Order::find($e->order_id);
        return [
            'id' => (int) $e->id,
            'order_id' => (int) $e->order_id,
            'trade_no' => $order?->trade_no,
            'order_status' => $order !== null ? (int) $order->status : null,
            'user_id' => (int) $e->user_id,
            'user_email' => $user?->email,
            'user_shard_id' => $user?->shard_id !== null ? (int) $user->shard_id : null,
            'user_shard_kind' => $user !== null ? (int) ($user->shard_kind ?? 0) : null,
            'reason' => $e->reason,
            'state' => $e->state,
            'handler' => $e->handler,
            'resolution_note' => $e->resolution_note,
            'created_at' => (int) $e->created_at,
            'resolved_at' => $e->resolved_at !== null ? (int) $e->resolved_at : null,
        ];
    }

    /**
     * The queue page's data: open/closed exception rows (four-value
     * reason taxonomy incl. autosign_suspended, B2 chief-review
     * ruling) PLUS the live subscription-refusal classes F/G — the
     * same queries shard:inspect reports daily, merged per user
     * (a user in both classes appears once with both class tags;
     * B3 filing F-B3-03). Disposition for an F/G user is the same
     * repair entry the exception rows use.
     */
    public function exceptions(Request $request)
    {
        $state = (string) $request->input('state', ShardFulfillmentException::STATE_OPEN);
        $query = ShardFulfillmentException::query()->orderByDesc('id');
        if ($state !== 'all') {
            $query->where('state', $state);
        }
        $rows = $query->limit(500)->get();
        $users = User::whereIn('id', $rows->pluck('user_id')->unique()->all())->get()->keyBy('id');
        $orders = Order::whereIn('id', $rows->pluck('order_id')->unique()->all())->get()->keyBy('id');

        $byReason = [];
        foreach ([
            ShardAttributionService::EXC_NO_CANDIDATE,
            ShardAttributionService::EXC_ATTRIBUTION_MISSING,
            ShardAttributionService::EXC_GROUP_UNAVAILABLE,
            ShardAttributionService::EXC_AUTOSIGN_SUSPENDED,
        ] as $reason) {
            $byReason[$reason] = ShardFulfillmentException::where('state', ShardFulfillmentException::STATE_OPEN)
                ->where('reason', $reason)->count();
        }

        $refusals = $this->subscriptionRefusals();

        return $this->success([
            'items' => $rows->map(fn (ShardFulfillmentException $e) => $this->exceptionPayload(
                $e,
                $users->get($e->user_id),
                $orders->get($e->order_id)
            ))->all(),
            'open_by_reason' => $byReason,
            'refusals' => $refusals['items'],
            'refusals_meta' => $refusals['meta'],
            'serving_shards' => ServerShard::whereIn('status', [
                ServerShard::STATUS_SERVING, ServerShard::STATUS_EXIT_ONLY,
            ])->orderBy('id')->get(['id', 'name', 'status'])
                ->map(fn (ServerShard $s) => [
                    'id' => (int) $s->id, 'name' => $s->name, 'status' => (int) $s->status,
                ])->all(),
        ]);
    }

    /**
     * Live F/G refusal classes, identical queries to ShardInspect
     * (B3), merged per user with class tags.
     *
     * @return array{items: list<array{user_id: int, email: ?string, classes: list<string>, shard_id: ?int, shard_kind: int, plan_id: ?int, expired_at: ?int}>, meta: array{limit: int, total_f: int, returned_f: int, truncated_f: bool, total_g: int, returned_g: int, truncated_g: bool}}
     */
    private function subscriptionRefusals(): array
    {
        $merged = [];
        $add = function (User $user, string $class) use (&$merged) {
            $id = (int) $user->id;
            if (!isset($merged[$id])) {
                $merged[$id] = [
                    'user_id' => $id,
                    'email' => $user->email,
                    'classes' => [],
                    'shard_id' => $user->shard_id !== null ? (int) $user->shard_id : null,
                    'shard_kind' => (int) ($user->shard_kind ?? 0),
                    'plan_id' => $user->plan_id !== null ? (int) $user->plan_id : null,
                    'expired_at' => $user->expired_at !== null ? (int) $user->expired_at : null,
                ];
            }
            $merged[$id]['classes'][] = $class;
        };

        // F-P-08-17: the per-class cap stays, but it must no longer be
        // silent - totals and truncation flags travel with the list so
        // the admin page can tell a complete list from a truncated one.
        $limit = 200;
        $totalF = 0;
        $returnedF = 0;
        $preparingIds = ServerShard::where('status', ServerShard::STATUS_PREPARING)->pluck('id')->all();
        if ($preparingIds !== []) {
            $totalF = User::whereIn('shard_id', $preparingIds)->count();
            $classF = User::whereIn('shard_id', $preparingIds)->orderBy('id')->limit($limit)->get();
            $returnedF = $classF->count();
            foreach ($classF as $user) {
                $add($user, 'F');
            }
        }
        $classGQuery = fn () => User::query()
            ->where(function ($q) {
                $q->where(fn ($w) => $w->whereIn('plan_id', ShardAttributionService::PAID_PLAN_IDS)
                        ->whereIn('shard_kind', [ShardAttributionService::KIND_TEMPORARY, ShardAttributionService::KIND_LEGACY]))
                    // F-P-08-18 + F-P-30-12: the per-plan required-kind
                    // rules live in the canonical
                    // ShardAttributionService::PLAN_REQUIRED_KIND map
                    // alongside PAID_PLAN_IDS, not as plan-id literals
                    // hardcoded in this controller. The G class covers
                    // plans 1/2/4 only (the {1,2,4} subset of the
                    // canonical map); plans 3/5 stay on the paid branch
                    // above, exactly as before the canonicalisation.
                    ->orWhere(function ($w) {
                        foreach (array_intersect_key(ShardAttributionService::PLAN_REQUIRED_KIND, array_flip([1, 2, 4])) as $planId => $requiredKind) {
                            $w->orWhere(fn ($x) => $x->where('plan_id', $planId)
                                ->where('shard_kind', '!=', $requiredKind));
                        }
                    });
            });
        $totalG = $classGQuery()->count();
        $classG = $classGQuery()->orderBy('id')->limit($limit)->get();
        $returnedG = $classG->count();
        foreach ($classG as $user) {
            $add($user, 'G');
        }
        return [
            'items' => array_values($merged),
            'meta' => [
                'limit' => $limit,
                'total_f' => $totalF,
                'returned_f' => $returnedF,
                'truncated_f' => $totalF > $returnedF,
                'total_g' => $totalG,
                'returned_g' => $returnedG,
                'truncated_g' => $totalG > $returnedG,
            ],
        ];
    }

    public function exceptionDetail(Request $request, $id)
    {
        $exception = ShardFulfillmentException::findOrFail((int) $id);
        $user = User::find($exception->user_id);
        $order = Order::find($exception->order_id);
        return $this->success([
            'exception' => $this->exceptionPayload($exception, $user, $order),
            'user' => $user ? [
                'id' => (int) $user->id,
                'email' => $user->email,
                'plan_id' => $user->plan_id !== null ? (int) $user->plan_id : null,
                'expired_at' => $user->expired_at !== null ? (int) $user->expired_at : null,
                'transfer_enable' => $user->transfer_enable !== null ? (int) $user->transfer_enable : null,
                'shard_id' => $user->shard_id !== null ? (int) $user->shard_id : null,
                'shard_kind' => (int) ($user->shard_kind ?? 0),
            ] : null,
            'audit' => $user ? UserShardLog::where('user_id', $user->id)->orderByDesc('id')->limit(20)->get()
                ->map(fn (UserShardLog $log) => [
                    'id' => (int) $log->id,
                    'from_shard_id' => $log->from_shard_id !== null ? (int) $log->from_shard_id : null,
                    'to_shard_id' => $log->to_shard_id !== null ? (int) $log->to_shard_id : null,
                    'from_kind' => (int) $log->from_kind,
                    'to_kind' => (int) $log->to_kind,
                    'reason' => $log->reason,
                    'order_id' => $log->order_id !== null ? (int) $log->order_id : null,
                    'actor' => $log->actor,
                    'created_at' => (int) $log->created_at,
                ])->all() : [],
        ]);
    }

    /**
     * Disposition: repair the attribution, then re-drive the order
     * open through the SAME code path the checker job uses
     * (OrderService::open on a PROCESSING order), and read back the
     * four end states (order / attribution / entitlement /
     * disposition audit) as the closure evidence (contract C18).
     * A repair that still cannot fulfil leaves the exception open
     * with its (possibly refreshed) reason — reported, not hidden.
     */
    public function exceptionRepair(Request $request, $id)
    {
        $data = $request->validate(['target_shard_id' => 'required|integer']);
        $exception = ShardFulfillmentException::findOrFail((int) $id);
        if ($exception->state !== ShardFulfillmentException::STATE_OPEN) {
            return $this->fail([422, '异常已关闭, 不能重复处置']);
        }
        $actor = $this->actor($request);
        $user = User::findOrFail((int) $exception->user_id);
        // FIX-P11 (F-P-08-34): the attribution repair and the order
        // re-open are one disposition. Previously a failed open() left
        // the repair committed with the order still unopened (a silent
        // half-completed state); now a failed open rolls the repair
        // back too, the exception stays open, and the disposition can
        // be retried as a whole.
        // F-P-08-19: the order is re-read under lock INSIDE the
        // transaction (the old code judged status/paid_at on a
        // pre-transaction snapshot), and the dead open-error variable
        // (only ever assigned on the failure path, which returns
        // immediately) is gone - the success payload carries the
        // explicit constant null for response compatibility.
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($user, $data, $actor, $exception) {
                $this->attribution->repairAttribution(
                    $user,
                    (int) $data['target_shard_id'],
                    $actor
                );
                $order = Order::query()->lockForUpdate()->find($exception->order_id);
                if ($order && (int) $order->status === Order::STATUS_PROCESSING && !empty($order->paid_at)) {
                    (new OrderService($order))->open();
                }
            });
        } catch (ShardException $e) {
            return $this->fail([422, $e->getMessage()], ['reason' => $e->reason]);
        } catch (\Throwable $e) {
            return $this->fail([422, '修复已回滚, 订单开通失败: ' . $e->getMessage()]);
        }

        $order = Order::find($exception->order_id);
        $user = User::find($exception->user_id);
        $exception->refresh();
        $order?->refresh();
        return $this->success([
            'order' => $order ? [
                'id' => (int) $order->id,
                'trade_no' => $order->trade_no,
                'status' => (int) $order->status,
            ] : null,
            'attribution' => $user ? [
                'shard_id' => $user->shard_id !== null ? (int) $user->shard_id : null,
                'shard_kind' => (int) ($user->shard_kind ?? 0),
            ] : null,
            'entitlement' => $user ? [
                'plan_id' => $user->plan_id !== null ? (int) $user->plan_id : null,
                'expired_at' => $user->expired_at !== null ? (int) $user->expired_at : null,
                'transfer_enable' => $user->transfer_enable !== null ? (int) $user->transfer_enable : null,
            ] : null,
            'exception' => [
                'id' => (int) $exception->id,
                'state' => $exception->state,
                'handler' => $exception->handler,
                'resolved_at' => $exception->resolved_at !== null ? (int) $exception->resolved_at : null,
            ],
            'audit_tail' => $user ? UserShardLog::where('user_id', $user->id)->orderByDesc('id')->limit(5)->get()
                ->map(fn (UserShardLog $log) => [
                    'id' => (int) $log->id,
                    'reason' => $log->reason,
                    'to_shard_id' => $log->to_shard_id !== null ? (int) $log->to_shard_id : null,
                    'to_kind' => (int) $log->to_kind,
                    'actor' => $log->actor,
                    'created_at' => (int) $log->created_at,
                ])->all() : [],
            'open_error' => null,
            'closed' => $exception->state === ShardFulfillmentException::STATE_RESOLVED
                && ($order === null || (int) $order->status === Order::STATUS_COMPLETED),
        ]);
    }

    /**
     * Disposition: close the exception row by hand (the order itself
     * is NOT fulfilled by this action — the page labels it as such).
     */
    public function exceptionResolve(Request $request, $id)
    {
        try {
            $exception = $this->attribution->resolveException((int) $id, $this->actor($request));
        } catch (ShardException $e) {
            return $this->fail([422, $e->getMessage()], ['reason' => $e->reason]);
        }
        return $this->success(['exception' => $this->exceptionPayload($exception)]);
    }

    /**
     * Disposition: refund-close the exception row. B4 deliberately
     * moves NO money here: the panel's standing policy is no-refund
     * and there is no existing paid-order refund primitive to reuse
     * (OrderService::cancel covers PENDING orders only). The money
     * return, when an operator decides it for a paid-but-
     * unfulfillable order, goes through the existing admin balance
     * adjustment; this action records the queue disposition with
     * the operator's reference note in the response and the handler
     * on the row. The note is mandatory so the bookkeeping close
     * always names its external money reference.
     */
    public function exceptionRefundClose(Request $request, $id)
    {
        $data = $request->validate(['note' => 'required|string|max:255']);
        $exception = ShardFulfillmentException::findOrFail((int) $id);
        $order = Order::find($exception->order_id);
        if ($order && (int) $order->status === Order::STATUS_COMPLETED) {
            return $this->fail([422, '订单已履约完成, 不能以退款关闭']);
        }
        try {
            $exception = $this->attribution->markExceptionRefunded((int) $id, $this->actor($request), $data['note']);
        } catch (ShardException $e) {
            return $this->fail([422, $e->getMessage()], ['reason' => $e->reason]);
        }
        return $this->success([
            'exception' => $this->exceptionPayload($exception),
            'order_status' => $order !== null ? (int) $order->status : null,
            'refund_note' => $data['note'],
            'money_moved_by_this_action' => false,
        ]);
    }

    // ---------------------------------------------------------------
    // User attribution view + move initiation (design §8.4)
    // ---------------------------------------------------------------

    public function userAttribution(Request $request, $userId)
    {
        $user = User::findOrFail((int) $userId);
        return $this->success([
            'user' => [
                'id' => (int) $user->id,
                'email' => $user->email,
                'plan_id' => $user->plan_id !== null ? (int) $user->plan_id : null,
                'expired_at' => $user->expired_at !== null ? (int) $user->expired_at : null,
                'shard_id' => $user->shard_id !== null ? (int) $user->shard_id : null,
                'shard_kind' => (int) ($user->shard_kind ?? 0),
                'banned' => (bool) $user->banned,
            ],
            'shard' => $user->shard_id
                ? ServerShard::find($user->shard_id)?->only(['id', 'name', 'status', 'capacity'])
                : null,
            'move_enabled' => $this->phase->moveEnabled(),
            // F-P-08-20: whitelist through movePayload() like every
            // other move surface - never the raw model attributes.
            'in_flight_move' => ($inFlight = ShardMove::where('user_id', $user->id)
                ->where('state', ShardMove::STATE_PREPARED)->orderByDesc('id')->first())
                ? $this->movePayload($inFlight) : null,
            'open_exceptions' => ShardFulfillmentException::where('user_id', $user->id)
                ->where('state', ShardFulfillmentException::STATE_OPEN)->orderByDesc('id')->get()
                ->map(fn (ShardFulfillmentException $e) => $this->exceptionPayload($e, $user))->all(),
            'audit' => UserShardLog::where('user_id', $user->id)->orderByDesc('id')->limit(20)->get()
                ->map(fn (UserShardLog $log) => [
                    'id' => (int) $log->id,
                    'from_shard_id' => $log->from_shard_id !== null ? (int) $log->from_shard_id : null,
                    'to_shard_id' => $log->to_shard_id !== null ? (int) $log->to_shard_id : null,
                    'from_kind' => (int) $log->from_kind,
                    'to_kind' => (int) $log->to_kind,
                    'reason' => $log->reason,
                    'order_id' => $log->order_id !== null ? (int) $log->order_id : null,
                    'actor' => $log->actor,
                    'created_at' => (int) $log->created_at,
                ])->all(),
            'serving_shards' => ServerShard::where('status', ServerShard::STATUS_SERVING)
                ->orderBy('id')->get(['id', 'name', 'status'])
                ->map(fn (ServerShard $s) => [
                    'id' => (int) $s->id, 'name' => $s->name, 'status' => (int) $s->status,
                ])->all(),
        ]);
    }

    public function userMove(Request $request, $userId)
    {
        $data = $request->validate(['to_shard_id' => 'required|integer']);
        try {
            $move = $this->moves->initiate((int) $userId, (int) $data['to_shard_id'], $this->actor($request));
        } catch (ShardException $e) {
            return $this->fail([422, $e->getMessage()], ['reason' => $e->reason]);
        }
        return $this->success(['move' => [
            'id' => (int) $move->id,
            'user_id' => (int) $move->user_id,
            'from_shard_id' => $move->from_shard_id !== null ? (int) $move->from_shard_id : null,
            'to_shard_id' => (int) $move->to_shard_id,
            'state' => $move->state,
            'prepared_at' => $move->prepared_at !== null ? (int) $move->prepared_at : null,
            'actor' => $move->actor,
        ]]);
    }

    public function moveWithdraw(Request $request, $moveId)
    {
        try {
            $move = $this->moves->withdraw((int) $moveId, $this->actor($request));
        } catch (ShardException $e) {
            return $this->fail([422, $e->getMessage()], ['reason' => $e->reason]);
        }
        return $this->success(['move' => [
            'id' => (int) $move->id,
            'state' => $move->state,
            'failure_reason' => $move->failure_reason,
        ]]);
    }

    // ------------------------------------------------------------------
    // B5: switch flips and the move executor.
    // ------------------------------------------------------------------

    /** Recent move process records for the list page's move section. */
    public function movesList(Request $request)
    {
        $moves = ShardMove::query()->orderByDesc('id')->limit(100)->get();
        $users = User::whereIn('id', $moves->pluck('user_id')->unique()->all())
            ->get()->keyBy('id');
        return $this->success([
            'moves' => $moves->map(fn (ShardMove $m) => $this->movePayload($m) + [
                'user_email' => $users->get($m->user_id)?->email,
            ])->all(),
        ]);
    }


    private function movePayload(ShardMove $move): array
    {
        return [
            'id' => (int) $move->id,
            'user_id' => (int) $move->user_id,
            'from_shard_id' => $move->from_shard_id !== null ? (int) $move->from_shard_id : null,
            'to_shard_id' => (int) $move->to_shard_id,
            'state' => $move->state,
            'prepared_at' => $move->prepared_at !== null ? (int) $move->prepared_at : null,
            'committed_at' => $move->committed_at !== null ? (int) $move->committed_at : null,
            'converged_at' => $move->converged_at !== null ? (int) $move->converged_at : null,
            'verify_first_at' => $move->verify_first_at !== null ? (int) $move->verify_first_at : null,
            'failure_reason' => $move->failure_reason,
            'actor' => $move->actor,
        ];
    }

    private function phasePayload(): array
    {
        return [
            'activation_state' => $this->phase->activationState(),
            'autosign' => $this->phase->autosignEnabled(),
            'boundary' => $this->phase->boundaryEnabled(),
            'move' => $this->phase->moveEnabled(),
        ];
    }

    /**
     * Flip one of the three switches (B5 write path). The activation
     * state is deliberately NOT flippable here - it belongs to the
     * INV-14 activation sequence (shard:activate). Boundary disable
     * carries the contract 5.2 guard in the phase service.
     */
    public function switches(Request $request)
    {
        $data = $request->validate([
            'key' => 'required|in:autosign,boundary,move',
            'value' => 'required|boolean',
        ]);
        $actor = $this->actor($request);
        try {
            match ($data['key']) {
                'autosign' => $this->phase->setAutosignEnabled((bool) $data['value'], $actor),
                'boundary' => $this->phase->setBoundaryEnabled((bool) $data['value'], $actor),
                'move' => $this->phase->setMoveEnabled((bool) $data['value'], $actor),
            };
        } catch (ShardException $e) {
            return $this->fail([422, $e->getMessage()], ['reason' => $e->reason]);
        } catch (\DomainException $e) {
            return $this->fail([422, $e->getMessage()]);
        }
        return $this->success(['phase' => $this->phasePayload()]);
    }

    /** Advance a prepared move to committed (executor; switch-gated). */
    public function moveCommit(Request $request, $moveId)
    {
        try {
            $move = $this->executor->commit((int) $moveId, $this->actor($request));
        } catch (ShardException $e) {
            return $this->fail([422, $e->getMessage()], ['reason' => $e->reason]);
        }
        return $this->success(['move' => $this->movePayload($move)]);
    }

    /** Evaluate the 7.2 convergence criteria for a committed move. */
    public function moveVerify(Request $request, $moveId)
    {
        try {
            $result = $this->executor->verifyConvergence((int) $moveId);
        } catch (ShardException $e) {
            return $this->fail([422, $e->getMessage()], ['reason' => $e->reason]);
        }
        return $this->success([
            'move' => $this->movePayload($result['move']),
            'converged' => $result['converged'],
            'checks' => $result['checks'],
        ]);
    }

    /**
     * Fail a move with an explicit disposition. rollback=true returns
     * the attribution to the origin group (committed moves only);
     * the default records that the attribution stays at the target
     * pending manual disposition.
     */
    public function moveFail(Request $request, $moveId)
    {
        $data = $request->validate([
            'reason' => 'required|string|max:255',
            'rollback' => 'sometimes|boolean',
        ]);
        try {
            $move = $this->executor->fail(
                (int) $moveId,
                (string) $data['reason'],
                $this->actor($request),
                (bool) ($data['rollback'] ?? false)
            );
        } catch (ShardException $e) {
            return $this->fail([422, $e->getMessage()], ['reason' => $e->reason]);
        }
        return $this->success(['move' => $this->movePayload($move)]);
    }

    /**
     * Disposition for the F/G subscription-refusal classes (§8.3):
     * these users have no exception row (no order is attached), so
     * the disposition is the bare attribution repair plus readback.
     * With no target the service restores in place or allocates;
     * with an explicit target it re-points under the capacity layer.
     */
    public function userRepair(Request $request, $userId)
    {
        $data = $request->validate(['target_shard_id' => 'nullable|integer']);
        $user = User::findOrFail((int) $userId);
        try {
            $result = $this->attribution->repairAttribution(
                $user,
                $data['target_shard_id'] ?? null,
                $this->actor($request)
            );
        } catch (ShardException $e) {
            return $this->fail([422, $e->getMessage()], ['reason' => $e->reason]);
        }
        $user->refresh();
        return $this->success([
            'repair' => $result,
            'attribution' => [
                'shard_id' => $user->shard_id !== null ? (int) $user->shard_id : null,
                'shard_kind' => (int) ($user->shard_kind ?? 0),
            ],
        ]);
    }
}
