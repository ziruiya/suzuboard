<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UserGenerate;
use App\Http\Requests\Admin\UserSendMail;
use App\Http\Requests\Admin\UserUpdate;
use App\Jobs\SendEmailJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\AuthService;
use App\Services\GovSpeedEnforcementService;
use App\Services\Plugin\HookManager;
use App\Services\UserService;
use App\Traits\AdminFilterWhitelist;
use App\Traits\QueryOperators;
use App\Utils\AdminSorting;
use App\Utils\Helper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class UserController extends Controller
{
    use QueryOperators;
    use AdminFilterWhitelist;

    // FIX-P10: v2_user columns open to admin filtering. Credential
    // columns (password, password_algo, password_salt, token) are
    // deliberately excluded so they cannot be probed through filters.
    // 'total_used' is the computed (u + d) alias and 'group_ids' the
    // legacy alias for group_id, both handled in buildFilterQuery().
    private const FILTERABLE_COLUMNS = [
        'id', 'invite_user_id', 'telegram_id', 'email', 'uuid',
        'balance', 'discount', 'commission_type', 'commission_rate',
        'commission_balance', 't', 'u', 'd', 'transfer_enable',
        'banned', 'is_admin', 'is_staff', 'last_login_at',
        'last_login_ip', 'group_id', 'group_ids', 'plan_id',
        'speed_limit', 'remind_expire', 'remind_traffic', 'expired_at',
        'remarks', 'enterprise_kit_id', 'machine_fulfillment_id',
        'total_used', 'created_at', 'updated_at',
    ];

    // FIX-P10: relations reachable through "relation.field" filters,
    // mapped to the fields open to filtering on each relation.
    private const FILTERABLE_RELATIONS = [
        'invite_user' => ['id', 'email'],
        'plan' => ['id', 'name'],
        'group' => ['id', 'name'],
    ];

    public function resetSecret(Request $request)
    {
        $request->validate(['id' => 'required|integer']);
        $user = User::find($request->input('id'));
        if (!$user)
            return $this->fail([400202, '用户不存在']);
        // subtoken-grace V1.0 (R-01): admin resets are always secure mode —
        // any grace prev is cleared in the same transaction, zero grace.
        try {
            $user = app(\App\Services\SubscriptionTokenService::class)
                ->resetForAdmin($user, (int) $request->user()->id);
            $result = true;
        } catch (\Exception $e) {
            // F-P-09-11: a failed reset must not masquerade as HTTP
            // success - surface it as a failure response.
            Log::error($e);
            return $this->fail([500, '重置失败']);
        }

        if ($result) {
            HookManager::call('admin.user.secret.reset', [
                'user' => $user,
                'request' => $request,
            ]);
        }

        return $this->success($result);
    }

    // Apply filters and sorts to the query builder.
    private function applyFiltersAndSorts(Request $request, Builder|QueryBuilder $builder, array $aliases = [], array|string $defaultSort = []): void
    {
        $this->applyFilters($request, $builder);
        $this->applySorting($request, $builder, $aliases, $defaultSort);
    }

    // Apply filters to the query builder.
    private function applyFilters(Request $request, Builder|QueryBuilder $builder): void
    {
        if (!$request->has('filter')) {
            return;
        }

        collect($request->input('filter'))->each(function ($filter) use ($builder) {
            if (!is_array($filter)
                || !$this->isWhitelistedFilterField($filter['id'] ?? null, self::FILTERABLE_COLUMNS, self::FILTERABLE_RELATIONS)
                || !array_key_exists('value', $filter)) {
                return;
            }
            $field = $filter['id'];
            $value = $filter['value'];
            $logic = strtolower($filter['logic'] ?? 'and');

            if ($logic === 'or') {
                $builder->orWhere(function ($query) use ($field, $value) {
                    $this->buildFilterQuery($query, $field, $value);
                });
            } else {
                $builder->where(function ($query) use ($field, $value) {
                    $this->buildFilterQuery($query, $field, $value);
                });
            }
        });
    }

    // Build one filter query condition.
    private function buildFilterQuery(Builder|QueryBuilder $query, string $field, mixed $value): void
    {
        // 处理关联查询
        if (str_contains($field, '.')) {
            if (!method_exists($query, 'whereHas')) {
                return;
            }
            [$relation, $relationField] = explode('.', $field);
            $query->whereHas($relation, function ($q) use ($relationField, $value) {
                if (is_array($value)) {
                    $values = $relationField === 'email'
                        ? array_map(static fn ($value) => User::normalizeEmail((string) $value), $value)
                        : $value;
                    $q->whereIn($relationField, $values);
                } elseif (is_string($value) && str_contains($value, ':')) {
                    [$operator, $filterValue] = explode(':', $value, 2);
                    if ($relationField === 'email') {
                        $filterValue = User::normalizeEmail($filterValue);
                    }
                    $this->applyQueryCondition($q, $relationField, $operator, $filterValue);
                } else {
                    $filterValue = $relationField === 'email' ? User::normalizeEmail((string) $value) : $value;
                    $q->where($relationField, 'like', '%' . addcslashes((string) $filterValue, '%_\\') . '%');
                }
            });
            return;
        }

        // 处理数组值的 'in' 操作
        if (is_array($value)) {
            $values = $field === 'email'
                ? array_map(static fn ($value) => User::normalizeEmail((string) $value), $value)
                : $value;
            $query->whereIn($field === 'group_ids' ? 'group_id' : $field, $values);
            return;
        }

        // 处理基于运算符的过滤
        if (!is_string($value) || !str_contains($value, ':')) {
            $filterValue = $field === 'email' ? User::normalizeEmail((string) $value) : $value;
            $query->where($field, 'like', '%' . addcslashes((string) $filterValue, '%_\\') . '%');
            return;
        }

        [$operator, $filterValue] = explode(':', $value, 2);
        if ($field === 'email') {
            $filterValue = User::normalizeEmail($filterValue);
        }

        // 转换数字字符串为适当的类型
        if (is_numeric($filterValue)) {
            $filterValue = strpos($filterValue, '.') !== false
                ? (float) $filterValue
                : (int) $filterValue;
        }

        // 处理计算字段
        $queryField = match ($field) {
            'total_used' => DB::raw('(u + d)'),
            default => $field
        };

        $this->applyQueryCondition($query, $queryField, $operator, $filterValue);
    }

    // Apply sorting rules to the query builder.
    private function applySorting(Request $request, Builder|QueryBuilder $builder, array $aliases, array|string $defaultSort): void
    {
        $sorts = AdminSorting::normalize(
            $request->input('sort', $defaultSort),
            $request->input('sort_type', 'DESC'),
            $builder instanceof Builder ? $builder->getModel() : new User(),
            $aliases
        );

        foreach ($sorts as [$field, $direction]) {
            $builder->orderBy($field, $direction);
        }
    }

    // Resolve bulk operation scope and normalize user_ids.
    // FIX-P3 (F-P-09-5/F-P-09-69): fail-closed. The scope must be given
    // explicitly and be one of the legal values; a missing or malformed
    // scope is rejected by every caller and must never fall back to
    // 'all' (or be inferred from user_ids/filter), otherwise an empty
    // or malformed request would act on every user, admins included.
    private function resolveScope(Request $request): array
    {
        $scope = $request->input('scope');
        $userIds = $request->input('user_ids');

        if (!is_string($scope) || !in_array($scope, ['selected', 'filtered', 'all'], true)) {
            return [
                'scope' => null,
                'user_ids' => [],
                'error' => true,
            ];
        }

        $normalizedIds = [];
        if ($scope === 'selected') {
            $normalizedIds = is_array($userIds) ? $userIds : [];
            $normalizedIds = array_values(array_unique(array_map(static function ($v) {
                return is_numeric($v) ? (int) $v : null;
            }, $normalizedIds)));
            $normalizedIds = array_values(array_filter($normalizedIds, static fn($v) => is_int($v)));
        }

        return [
            'scope' => $scope,
            'user_ids' => $normalizedIds,
            'error' => false,
        ];
    }

    // FIX2-P3 (P3-1): the full set of request parameters applyFilters()
    // actually consumes is the 'filter' array alone (each entry:
    // id/value, plus an optional logic flag). sort/sort_type/current/
    // pageSize are ordering/pagination, never filter conditions.
    // An entry is an *effective* filter condition iff applyFilters()
    // would turn it into a query condition, i.e. it is an array whose
    // 'id' is whitelisted in FILTERABLE_COLUMNS / FILTERABLE_RELATIONS
    // and which carries a 'value' key. Entries with unknown/illegal
    // ids, malformed shapes or no value are silently dropped by
    // applyFilters() and therefore do NOT count.
    private function hasEffectiveFilter(Request $request): bool
    {
        $filters = $request->input('filter');
        if (!is_array($filters)) {
            return false;
        }
        foreach ($filters as $filter) {
            if (is_array($filter)
                && $this->isWhitelistedFilterField($filter['id'] ?? null, self::FILTERABLE_COLUMNS, self::FILTERABLE_RELATIONS)
                && array_key_exists('value', $filter)) {
                return true;
            }
        }
        return false;
    }

    // FIX-P3: shared guard for the bulk endpoints (ban/sendMail/dumpCSV).
    // Returns a 422 response when the scope is missing or illegal, so the
    // caller can bail out before touching any user.
    // FIX2-P3 (P3-1): scope='filtered' with no effective filter condition
    // is equivalent to scope='all' and must likewise be rejected with
    // 422 -- 'filtered' may only ever act on the filtered subset. An
    // explicit scope='all' remains a legal, deliberate choice and is
    // untouched. Sorting is validated first (when the caller supplies
    // its sort defaults) so a malformed sort keeps surfacing the
    // existing ApiException('排序参数有误') instead of being masked.
    private function scopeGuard(array $scopeInfo, ?Request $request = null, array|string $defaultSort = []): ?JsonResponse
    {
        if (!empty($scopeInfo['error'])) {
            return $this->fail([422, 'scope参数不合法']);
        }
        if (($scopeInfo['scope'] ?? null) === 'filtered'
            && $request !== null
            && !$this->hasEffectiveFilter($request)) {
            AdminSorting::normalize(
                $request->input('sort', $defaultSort),
                $request->input('sort_type', 'DESC'),
                new User(),
                []
            );
            return $this->fail([422, 'filtered范围必须提供有效过滤条件']);
        }
        return null;
    }

    // Fetch paginated user list (filters + sorting).
    public function fetch(Request $request)
    {
        $request->validate([
            'current' => 'nullable|integer|min:1',
            'pageSize' => 'nullable|integer|min:1|max:100',
        ]);
        $current = $request->input('current', 1);
        $pageSize = $request->input('pageSize', 10);

        $userModel = User::query()
            ->with(['plan:id,name', 'invite_user:id,email', 'group:id,name'])
            ->select((new User())->getTable() . '.*')
            ->selectRaw('(u + d) as total_used');

        $userModel = HookManager::filter('admin.user.fetch.query', $userModel, $request);

        $this->applyFiltersAndSorts($request, $userModel, ['total_used']);

        $users = $userModel->orderBy('id', 'desc')
            ->paginate($pageSize, ['*'], 'page', $current);

        $users->getCollection()->transform(function ($user): array {
            return self::transformUserData($user);
        });

        return $this->paginate($users);
    }

    // Transform user fields for API response.
    public static function transformUserData(User $user): array
    {
        $model = $user;
        $user = $user->toArray();
        $user['balance'] = $user['balance'] / 100;
        $user['commission_balance'] = $user['commission_balance'] / 100;
        // D-P1-21: token is hidden from serialization; read the model
        // attribute directly so the admin subscribe_url keeps working
        // without re-exposing the raw token field in the payload.
        $user['subscribe_url'] = Helper::getSubscribeUrl($model->token);
        return HookManager::filter('admin.user.transform', $user, $model);
    }

    public function getUserInfoById(Request $request)
    {
        $request->validate([
            'id' => 'required|numeric'
        ], [
            'id.required' => '用户ID不能为空'
        ]);
        $user = User::find($request->input('id'));
        if (!$user) {
            return $this->fail([400202, '用户不存在']);
        }
        $user = $user->load('invite_user');
        $user = HookManager::filter('admin.user.detail', $user, $request);
        return $this->success($user);
    }

    public function setInviteUser(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer|exists:App\\Models\\User,id',
            'invite_user_id' => 'nullable|integer|different:id|exists:App\\Models\\User,id',
        ]);
        $parent = $data['invite_user_id'] ?? null;
        $visited = [(int) $data['id']];
        $depth = 0;
        for ($cursor = $parent; $cursor; $cursor = User::find($cursor)?->invite_user_id) {
            // F-P-09-15: bound the walk - a chain deeper than any
            // legitimate invite tree is treated as corrupt data.
            if (++$depth > 100) {
                return $this->fail([422, '邀请链过深']);
            }
            if (in_array((int) $cursor, $visited, true)) {
                return $this->fail([422, '邀请关系不能形成循环']);
            }
            $visited[] = (int) $cursor;
        }
        // D-P1-18 (R-1): invite_user_id is not on the User $fillable
        // allow-list, so instance update() would silently discard it -
        // the endpoint reported success while the invite relation was
        // never persisted (OrderService::setInvite reads this column
        // for commission attribution). Write through forceFill.
        User::findOrFail($data['id'])->forceFill(['invite_user_id' => $parent])->save();
        return $this->success(true);
    }

    public function govStatus(Request $request)
    {
        $data = $request->validate(['id' => 'required|integer']);
        $userId = (int) $data['id'];
        if (!User::whereKey($userId)->exists()) {
            return $this->fail([400202, '用户不存在']);
        }

        $service = app(GovSpeedEnforcementService::class);
        $gov = null;
        $suppressedUntil = null;
        if (Schema::hasTable('suzu_gov_speed_overrides')) {
            $row = DB::table('suzu_gov_speed_overrides')->where('user_id', $userId)->first();
            if ($row) {
                $gov = ['status' => $row->status];
                foreach (['limit_bps', 'started_at', 'expires_at', 'released_at', 'evaluated_at', 'observed_24h_bytes', 'generation'] as $field) {
                    $gov[$field] = $row->$field === null ? null : (int) $row->$field;
                }
            }
            $suppressedUntil = $service->suppressionUntil($userId, now()->timestamp);
        }

        return $this->success([
            'user_id' => $userId,
            'exempt' => $service->isExemptUser($userId),
            'gov' => $gov,
            'suppressed_until' => $suppressedUntil,
        ]);
    }

    public function govRelease(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer',
            'generation' => 'required|integer',
            'expires_at' => 'required|integer',
        ]);
        $userId = (int) $data['id'];
        if (!User::whereKey($userId)->exists()) {
            return $this->fail([400202, '用户不存在']);
        }

        $adminId = (int) ($request->user()?->id ?? 0);
        $result = app(GovSpeedEnforcementService::class)->releaseByAdmin(
            $userId, $adminId, (int) $data['generation'], (int) $data['expires_at']
        );
        if ($result['released']) {
            return $this->success($result);
        }

        return in_array($result['reason'], ['stale_cycle', 'stale_decision'], true)
            ? $this->fail([409, '状态已变化，请刷新后重试'])
            : $this->fail([400, '该用户当前未被治理限速']);
    }

    public function update(UserUpdate $request)
    {
        $params = $request->validated();

        $user = User::find($request->input('id'));
        if (!$user) {
            return $this->fail([400202, '用户不存在']);
        }
        // Shard B2: remember the pre-update plan so a plan CHANGE
        // onto plan 3/5 can route the attribution through the
        // attribution service after the save (see below).
        $previousPlanId = $user->plan_id === null ? null : (int) $user->plan_id;
        if (isset($params['email'])) {
            $existingUser = User::byEmail($params['email'])->first();
            if ($existingUser && $existingUser->id !== $user->id) {
                return $this->fail([400201, '邮箱已被使用']);
            }
        }
        // 处理密码
        if (isset($params['password'])) {
            $params['password'] = password_hash($params['password'], PASSWORD_DEFAULT);
            $params['password_algo'] = NULL;
        } else {
            unset($params['password']);
        }
        // 处理订阅计划
        if (isset($params['plan_id'])) {
            $plan = Plan::find($params['plan_id']);
            if (!$plan) {
                return $this->fail([400202, '订阅计划不存在']);
            }
            $params['group_id'] = $plan->group_id;
        }
        // 处理邀请用户
        if ($request->has('invite_user_email')) {
            $email = $request->input('invite_user_email');
            if ($email === null || (is_string($email) && trim($email) === '')) {
                $params['invite_user_id'] = null;
            } else {
                if (!is_string($email)
                    || validator(['email' => User::normalizeEmail($email)], ['email' => 'email:strict'])->fails()) {
                    return $this->fail([422, '邀请人邮箱无效']);
                }
                $inviteUser = User::byEmail($email)->first();
                if (!$inviteUser) {
                    return $this->fail([422, '邀请人邮箱无效']);
                }
                if ($inviteUser->id === $user->id) {
                    return $this->fail([422, '不能设置自己为邀请人']);
                }
                $params['invite_user_id'] = $inviteUser->id;
            }
        }

        if (isset($params['balance'])) {
            $params['balance'] = $params['balance'] * 100;
        }
        if (isset($params['commission_balance'])) {
            $params['commission_balance'] = $params['commission_balance'] * 100;
        }

        // D-P1-18: the admin update payload carries privileged/financial
        // fields (is_admin, balance, plan_id, ...) that are no longer
        // mass-assignable on User. This endpoint is admin-only, so the
        // write goes through forceFill(); the primary key must never be
        // written back onto the model - validated() includes 'id' (the
        // lookup key) and a plugin filter could re-inject it, so 'id'
        // is stripped AFTER HookManager::filter has run.
        $params = HookManager::filter('admin.user.update.params', $params, $request, $user);
        unset($params['id']);

        HookManager::call('admin.user.update.before', [
            'user' => $user,
            'params' => $params,
            'request' => $request,
        ]);

        // SB-TA-013/014: a password change or a ban commits together
        // with the session revocation and the auth-version bump, in
        // one transaction. Previously the ban deleted tokens BEFORE
        // the banned flag was written (a login racing that window
        // could be issued a fresh token after the cleanup), and a
        // password-only edit kept every old token alive.
        $passwordChanged = isset($params['password']);
        $banning = isset($params['banned']) && (int) $params['banned'] === 1;

        try {
            $saved = $passwordChanged || $banning
                ? (new AuthService($user))->revokeAllSessionsAndBumpAuthVersion(
                    fn (User $lockedUser) => $lockedUser->forceFill($params)->save()
                )
                : $user->forceFill($params)->save();

            if (!$saved) {
                return $this->fail([500, '保存失败']);
            }
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }

        // Shard B2 (§3.6 admin plan-change path): a plan change onto
        // plan 3/5 routes the attribution through the attribution
        // service (allocation / legacy conversion), never a direct
        // field write; a change to an enterprise plan freezes the
        // attribution in place (§3.2) and needs no action. The hook
        // itself never fails the update — an unfulfillable state is
        // logged and stays visible to shard:inspect.
        if (isset($params['plan_id'])
            && (int) $params['plan_id'] !== $previousPlanId
            && in_array((int) $params['plan_id'], \App\Services\Shard\ShardAttributionService::PAID_PLAN_IDS, true)) {
            app(UserService::class)->applyAttributionAfterPlanChange(
                $user->refresh(), 'admin:' . $request->user()->id);
        }

        HookManager::call('admin.user.update.after', [
            'user' => $user->refresh(),
            'params' => $params,
            'request' => $request,
        ]);

        return $this->success(true);
    }

    // Export users to CSV.
    public function dumpCSV(Request $request)
    {
        ini_set('memory_limit', '512M');
        gc_enable(); // 启用垃圾回收

        $scopeInfo = $this->resolveScope($request);
        if ($guard = $this->scopeGuard($scopeInfo, $request)) {
            return $guard;
        }
        $scope = $scopeInfo['scope'];
        $userIds = $scopeInfo['user_ids'];

        if ($scope === 'selected') {
            if (empty($userIds)) {
                return $this->fail([422, 'user_ids不能为空']);
            }
        }

        // 优化查询：使用with预加载plan关系，避免N+1问题
        $query = User::query()
            ->with('plan:id,name')
            ->orderBy('id', 'asc')
            ->select([
                'id',
                'email',
                'balance',
                'commission_balance',
                'transfer_enable',
                'u',
                'd',
                'expired_at',
                'token',
                'plan_id'
            ]);

        if ($scope === 'selected') {
            $query->whereIn('id', $userIds);
        } elseif ($scope === 'filtered') {
            $this->applyFiltersAndSorts($request, $query);
        } // all: ignore filter/sort

        $filename = 'users_' . date('Y-m-d_His') . '.csv';

        // F-P-09-19: the CSV carries every in-scope user's subscribe
        // URL (a credential equivalent) - record who exported what
        // scope, so a leaked file is attributable.
        Log::info('admin.user.dump_csv', [
            'actor_id' => (int) ($request->user()?->id ?? 0),
            'scope' => $scope,
            'user_ids_count' => count($userIds),
            'filename' => $filename,
        ]);

        return response()->streamDownload(function () use ($query) {
            // 打开输出流
            $output = fopen('php://output', 'w');

            // 添加BOM标记，确保Excel正确显示中文
            fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

            // 写入CSV头部
            fputcsv($output, [
                '邮箱',
                '余额',
                '推广佣金',
                '总流量',
                '剩余流量',
                '套餐到期时间',
                '订阅计划',
                '订阅地址'
            ]);

            // 分批处理数据以减少内存使用
            $query->chunkById(500, function ($users) use ($output) {
                foreach ($users as $user) {
                    try {
                        $row = [
                            $user->email,
                            number_format($user->balance / 100, 2),
                            number_format($user->commission_balance / 100, 2),
                            Helper::trafficConvert($user->transfer_enable),
                            Helper::trafficConvert($user->transfer_enable - ($user->u + $user->d)),
                            $user->expired_at ? date('Y-m-d H:i:s', $user->expired_at) : '长期有效',
                            $user->plan ? $user->plan->name : '无订阅',
                            Helper::getSubscribeUrl($user->token)
                        ];
                        fputcsv($output, $row);
                    } catch (\Exception $e) {
                        Log::error('CSV导出错误: ' . $e->getMessage(), [
                            'user_id' => $user->id,
                            'email' => $user->email
                        ]);
                        continue; // 继续处理下一条记录
                    }
                }

                // 清理内存
                gc_collect_cycles();
            });

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"'
        ]);
    }

    public function generate(UserGenerate $request)
    {
        if ($request->input('email_prefix')) {
            // If generate_count is specified with email_prefix, generate multiple users with incremented emails
            if ($request->input('generate_count')) {
                return $this->multiGenerateWithPrefix($request);
            }
            
            // Single user generation with email_prefix
            $email = User::normalizeEmail($request->input('email_prefix') . '@' . $request->input('email_suffix'));

            if (User::byEmail($email)->exists()) {
                return $this->fail([400201, '邮箱已存在于系统中']);
            }

            $userService = app(UserService::class);
            try {
                // SG-04-R2-R1-R1: creation + INSERT in one guard transaction.
                $userService->createUserPersisted([
                    'email' => $email,
                    'password' => $request->input('password'),
                    'system_generated' => !$request->input('password'),
                    'plan_id' => $request->input('plan_id'),
                    'expired_at' => $request->input('expired_at'),
                ]);
            } catch (\Exception $e) {
                return $this->fail([500, '生成失败']);
            }
            return $this->success(true);
        }

        if ($request->input('generate_count')) {
            return $this->multiGenerate($request);
        }

        // F-P-09-20: neither branch matched - that is a parameter
        // error, not an empty success.
        return $this->fail([422, '参数不完整：email_prefix 与 generate_count 至少提供一项']);
    }

    // F-P-09-22: multiGenerate / multiGenerateWithPrefix share the
    // creation transaction, CSV export and JSON assembly through the
    // helpers below; they differ only in how emails are produced and
    // pre-checked.
    private function generatedUsersData(array $emails, Request $request): array
    {
        return array_map(fn ($email) => [
            'email' => $email,
            'password' => $request->input('password'),
            'system_generated' => !$request->input('password'),
            'plan_id' => $request->input('plan_id'),
            'expired_at' => $request->input('expired_at'),
        ], $emails);
    }

    private function persistGeneratedUsers(UserService $userService, array $usersData, Request $request): ?array
    {
        try {
            DB::beginTransaction();
            $users = [];
            foreach ($usersData as $userData) {
                $user = $userService->createUser($userData);
                $user->save();
                // Shard B2: batch-created users get their attribution
                // through the same post-creation hook as single
                // creation (UserService::createUserPersisted).
                $userService->applyAttributionAfterCreation($user, 'admin:' . $request->user()->id);
                $users[] = $user;
            }
            DB::commit();
            return $users;
        } catch (\Exception $e) {
            DB::rollBack();
            return null;
        }
    }

    private function generatedUsersResponse(array $users, Request $request)
    {
        // 判断是否导出 CSV
        if ($request->input('download_csv')) {
            $headers = [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => 'attachment; filename="users.csv"',
            ];
            $callback = function () use ($users, $request) {
                $handle = fopen('php://output', 'w');
                fputcsv($handle, ['账号', '密码', '过期时间', 'UUID', '创建时间', '订阅地址']);
                foreach ($users as $user) {
                    $user = $user->refresh();
                    $expireDate = $user['expired_at'] === NULL ? '长期有效' : date('Y-m-d H:i:s', $user['expired_at']);
                    $createDate = date('Y-m-d H:i:s', $user['created_at']);
                    $password = $request->input('password') ?? 'SYSTEM_GENERATED_RESET_REQUIRED';
                    $subscribeUrl = Helper::getSubscribeUrl($user['token']);
                    fputcsv($handle, [$user['email'], $password, $expireDate, $user['uuid'], $createDate, $subscribeUrl]);
                }
                fclose($handle);
            };
            return response()->streamDownload($callback, 'users.csv', $headers);
        }

        // 默认返回 JSON
        $data = collect($users)->map(function ($user) use ($request) {
            return [
                'email' => $user['email'],
                'password' => $request->input('password') ?? 'SYSTEM_GENERATED_RESET_REQUIRED',
                'expired_at' => $user['expired_at'] === NULL ? '长期有效' : date('Y-m-d H:i:s', $user['expired_at']),
                'uuid' => $user['uuid'],
                'created_at' => date('Y-m-d H:i:s', $user['created_at']),
                'subscribe_url' => Helper::getSubscribeUrl($user['token']),
            ];
        });
        return response()->json([
            'code' => 0,
            'message' => '批量生成成功',
            'data' => $data,
        ]);
    }

    private function multiGenerate(Request $request)
    {
        $userService = app(UserService::class);
        $count = (int) $request->input('generate_count');

        // F-P-09-21: pre-check each random email against the database
        // and the batch itself, retrying collisions instead of
        // failing the whole batch transaction on a duplicate.
        $emails = [];
        $guard = 0;
        while (count($emails) < $count) {
            if (++$guard > $count * 20) {
                return $this->fail([500, '生成失败']);
            }
            $email = User::normalizeEmail(Helper::randomChar(6) . '@' . $request->input('email_suffix'));
            if (in_array($email, $emails, true) || User::byEmail($email)->exists()) {
                continue;
            }
            $emails[] = $email;
        }

        $users = $this->persistGeneratedUsers($userService, $this->generatedUsersData($emails, $request), $request);
        if ($users === null) {
            return $this->fail([500, '生成失败']);
        }
        return $this->generatedUsersResponse($users, $request);
    }

    private function multiGenerateWithPrefix(Request $request)
    {
        $userService = app(UserService::class);
        $emailPrefix = $request->input('email_prefix');
        $emailSuffix = $request->input('email_suffix');
        $generateCount = (int) $request->input('generate_count');

        $emails = [];
        for ($i = 1; $i <= $generateCount; $i++) {
            $emails[] = User::normalizeEmail($emailPrefix . '_' . $i . '@' . $emailSuffix);
        }
        // Check if any of the emails with prefix already exist
        foreach ($emails as $email) {
            if (User::byEmail($email)->exists()) {
                return $this->fail([400201, '邮箱 ' . $email . ' 已存在于系统中']);
            }
        }

        $users = $this->persistGeneratedUsers($userService, $this->generatedUsersData($emails, $request), $request);
        if ($users === null) {
            return $this->fail([500, '生成失败']);
        }
        return $this->generatedUsersResponse($users, $request);
    }

    public function sendMail(UserSendMail $request)
    {
        ini_set('memory_limit', '512M');
        $scopeInfo = $this->resolveScope($request);
        if ($guard = $this->scopeGuard($scopeInfo, $request, 'created_at')) {
            return $guard;
        }
        $scope = $scopeInfo['scope'];
        $userIds = $scopeInfo['user_ids'];

        if ($scope === 'selected') {
            if (empty($userIds)) {
                return $this->fail([422, 'user_ids不能为空']);
            }
        }

        $builder = User::query()
            ->with('plan:id,name')
            ->orderBy('id', 'desc');

        if ($scope === 'filtered') {
            $this->applyFiltersAndSorts($request, $builder, defaultSort: 'created_at');
        } elseif ($scope === 'selected') {
            $builder->whereIn('id', $userIds);
        } // all: ignore filter/sort

        $subject = $request->input('subject');
        $content = $request->input('content');
        $appName = admin_setting('app_name', 'Suzu');
        $appUrl = admin_setting('app_url');

        $chunkSize = 1000;

        $builder->chunk($chunkSize, function ($users) use ($subject, $content, $appName, $appUrl) {
            foreach ($users as $user) {
                $vars = [
                    'app.name' => $appName,
                    'app.url' => $appUrl,
                    'now' => now()->format('Y-m-d H:i:s'),
                    'user.id' => $user->id,
                    'user.email' => $user->email,
                    'user.uuid' => $user->uuid,
                    'user.plan_name' => $user->plan?->name ?? '',
                    'user.expired_at' => $user->expired_at ? date('Y-m-d H:i:s', $user->expired_at) : '',
                    'user.transfer_enable' => (int) ($user->transfer_enable ?? 0),
                    'user.transfer_used' => (int) (($user->u ?? 0) + ($user->d ?? 0)),
                    'user.transfer_left' => (int) (($user->transfer_enable ?? 0) - (($user->u ?? 0) + ($user->d ?? 0))),
                ];

                $templateValue = [
                    'name' => $appName,
                    'url' => $appUrl,
                    'content' => $content,
                    'vars' => $vars,
                    'content_mode' => 'text',
                ];

                dispatch(new SendEmailJob([
                    'email' => $user->email,
                    'subject' => $subject,
                    'template_name' => 'notify',
                    'template_value' => $templateValue
                ], 'send_email_mass'));
            }
        });

        return $this->success(true);
    }

    public function ban(Request $request)
    {
        $scopeInfo = $this->resolveScope($request);
        if ($guard = $this->scopeGuard($scopeInfo, $request, 'created_at')) {
            return $guard;
        }
        $scope = $scopeInfo['scope'];
        $userIds = $scopeInfo['user_ids'];

        if ($scope === 'selected') {
            if (empty($userIds)) {
                return $this->fail([422, 'user_ids不能为空']);
            }
        }

        $builder = User::query()->orderBy('id', 'desc');

        if ($scope === 'filtered') {
            $this->applyFiltersAndSorts($request, $builder, defaultSort: 'created_at');
        } elseif ($scope === 'selected') {
            $builder->whereIn('id', $userIds);
        } // all: ignore filter/sort

        // F-P-09-16: a bulk ban must never be able to lock out the admin
        // surface itself. Administrators and the acting admin are always
        // excluded from the affected set, whatever the scope resolved to
        // (all / filtered / selected): one mistaken bulk operation can
        // no longer ban every admin (including the operator) and delete
        // all of their Sanctum tokens in a single request.
        $builder->where('is_admin', false)
            ->where('id', '!=', (int) ($request->user()?->id ?? 0));

        try {
            DB::transaction(function () use ($builder): void {
                $ids = (clone $builder)->reorder()->lockForUpdate()->pluck('id');
                $chunks = $ids->chunk(500);
                foreach ($chunks as $chunk) {
                    User::whereIn('id', $chunk)->increment('auth_version', 1, ['banned' => 1]);
                }
                foreach ($chunks as $chunk) {
                    \Laravel\Sanctum\PersonalAccessToken::where('tokenable_type', (new User())->getMorphClass())
                        ->whereIn('tokenable_id', $chunk)->delete();
                }
            });
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '处理失败']);
        }

        return $this->success(true);
    }

    // Delete user and related data.
    public function destroy(Request $request)
    {
        $request->validate([
            'id' => 'required|exists:App\Models\User,id'
        ], [
            'id.required' => '用户ID不能为空',
            'id.exists' => '用户不存在'
        ]);
        $user = User::find($request->input('id'));
        HookManager::call('admin.user.destroy.before', [
            'user' => $user,
            'request' => $request,
        ]);

        try {
            DB::beginTransaction();
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->first();
            if (!$lockedUser) {
                DB::rollBack();
                return $this->fail([400202, '用户不存在']);
            }
            $blockers = $this->collectDestroyBlockers($lockedUser);
            if ($blockers !== []) {
                DB::rollBack();
                return $this->fail([400, '用户存在资金或资金记录，无法删除：' . implode('；', $blockers)]);
            }

            $lockedUser->orders()->delete();
            $lockedUser->codes()->delete();
            $lockedUser->stat()->delete();
            $lockedUser->tickets()->delete();
            $lockedUser->delete();
            DB::commit();

            HookManager::call('admin.user.destroy.after', [
                'user' => $lockedUser,
                'request' => $request,
            ]);

            return $this->success(true);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e);
            return $this->fail([500, '删除失败']);
        }
    }

    /**
     * M05-C-025: pre-delete fund & financial-record gate (aligned with M01-001).
     *
     * @return string[]
     */
    private function collectDestroyBlockers(User $user): array
    {
        $userId = (int) $user->id;
        $reasons = [];

        if ((int) ($user->balance ?? 0) !== 0) {
            $reasons[] = '账户余额非零（balance=' . (int) $user->balance . '）';
        }
        if ((int) ($user->commission_balance ?? 0) !== 0) {
            $reasons[] = '佣金余额非零（commission_balance=' . (int) $user->commission_balance . '）';
        }
        // F-P-09-24: this pending check is outcome-subsumed by the
        // any-withdrawal check below, but it is NOT message-redundant:
        // A018UserDestroyFundGateTest pins that a pending withdrawal
        // surfaces the status=pending reason (and a settled-only
        // record must not). Kept deliberately; see build note.
        if (Schema::hasTable('suzu_commission_withdrawals') && DB::table('suzu_commission_withdrawals')
            ->where('user_id', $userId)
            ->where('status', 'pending')
            ->exists()) {
            $reasons[] = '存在待处理佣金提现（suzu_commission_withdrawals.status=pending）';
        }
        if ($user->orders()
            ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
            ->exists()) {
            $reasons[] = '存在未终态订单（PENDING/PROCESSING）';
        }
        if (Schema::hasTable('v2_commission_log') && DB::table('v2_commission_log')
            ->where(function ($query) use ($userId): void {
                $query->where('user_id', $userId)
                    ->orWhere('invite_user_id', $userId);
            })
            ->exists()) {
            $reasons[] = '存在佣金流水记录（v2_commission_log）';
        }
        if (Schema::hasTable('suzu_commission_withdrawals') && DB::table('suzu_commission_withdrawals')
            ->where('user_id', $userId)
            ->exists()) {
            $reasons[] = '存在佣金提现记录（suzu_commission_withdrawals）';
        }
        if (Schema::hasTable('suzu_order_payment_attempts') && DB::table('suzu_order_payment_attempts')
            ->whereIn('order_id', function ($query) use ($userId): void {
                $query->select('id')->from('v2_order')->where('user_id', $userId);
            })
            ->exists()) {
            $reasons[] = '存在订单支付尝试记录（suzu_order_payment_attempts）';
        }
        if (Schema::hasTable('suzu_order_receipts') && DB::table('suzu_order_receipts')
            ->whereIn('order_id', function ($query) use ($userId): void {
                $query->select('id')->from('v2_order')->where('user_id', $userId);
            })
            ->exists()) {
            $reasons[] = '存在订单收据记录（suzu_order_receipts）';
        }

        return $reasons;
    }
}
