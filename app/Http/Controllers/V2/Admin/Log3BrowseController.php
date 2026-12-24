<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Log3InvestigationGate;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
use Illuminate\Validation\ValidationException;

/**
 * BrowseLog viewer (design v2 SS6): server-rendered list page under
 * the admin secure path. The bare landing renders only the filter
 * form and the coverage line; any submitted query first passes the
 * shared Log3InvestigationGate (same admin whitelist setting and
 * reason requirement as the investigation workbench) and is written
 * to log3_access_audit. No JSON API, no export in v1.
 * (F-P-06-15: the concrete route segment and view name are kept out
 * of this comment on purpose; they are deployment fingerprints.)
 */
class Log3BrowseController extends Controller
{
    private const PAGE_SIZE = 50;
    private const TIMELINE_LIMIT = 1000;

    public function index(Request $request)
    {
        $view = [
            'title' => admin_setting('app_name', 'Suzu'),
            'coverage' => $this->coverage(),
            'filters' => [
                'user' => (string) $request->query('user', ''),
                'dest' => (string) $request->query('dest', ''),
                'from' => (string) $request->query('from', ''),
                'to' => (string) $request->query('to', ''),
                'reason' => (string) $request->query('reason', ''),
            ],
            'errors' => [],
            'result' => null,
        ];
        if (!$request->query('submitted')) {
            return view('admin.browse-log', $view);
        }

        try {
            app(Log3InvestigationGate::class)->handle($request, static fn () => null);
        } catch (ValidationException $e) {
            $view['errors'] = $e->errors();

            return view('admin.browse-log', $view);
        }
        $reason = (string) $request->attributes->get('log3_access_reason', '');

        [$result, $errors] = $this->runQuery($request);
        $view['errors'] = $errors;
        $view['result'] = $result;
        if ($result !== null) {
            $this->auditView($request, $reason, $result);
        }

        return view('admin.browse-log', $view);
    }

    /**
     * Coverage line data (SS6): freshness from the ingest ledger and
     * the near-24h gap node count from the latest purge reconcile.
     *
     * @return array{updated_label:?string, gap_nodes_24h:int}
     */
    private function coverage(): array
    {
        $coverage = ['updated_label' => null, 'gap_nodes_24h' => 0];
        if (!DatabaseSchema::hasTable('browse_ingest_log')) {
            return $coverage;
        }
        $maxHour = DB::table('browse_ingest_log')->max('hour_ts');
        if ($maxHour !== null) {
            $coverage['updated_label'] = CarbonImmutable::createFromTimestamp((int) $maxHour, 'UTC')
                ->setTimezone('Asia/Tokyo')->format('Y-m-d H:00');
        }
        if (DatabaseSchema::hasTable('log3_access_audit')) {
            $latest = DB::table('log3_access_audit')
                ->where('actor_id', 'log3:purge-retention')->where('action', 'cleanup')
                ->orderByDesc('id')->first(['scope']);
            $scope = $latest && is_string($latest->scope) ? json_decode($latest->scope, true) : null;
            if (is_array($scope) && is_int($scope['reconcile']['gap_nodes_24h'] ?? null)) {
                $coverage['gap_nodes_24h'] = $scope['reconcile']['gap_nodes_24h'];
            }
        }

        return $coverage;
    }

    /**
     * @return array{0:?array, 1:array<string,list<string>>}
     */
    private function runQuery(Request $request): array
    {
        $errors = [];
        $todayJst = CarbonImmutable::now('Asia/Tokyo')->startOfDay();
        $fromDate = trim((string) $request->query('from', ''));
        $toDate = trim((string) $request->query('to', ''));
        try {
            $from = $fromDate === '' ? $todayJst
                : CarbonImmutable::createFromFormat('Y-m-d', $fromDate, 'Asia/Tokyo')->startOfDay();
            $to = $toDate === '' ? $todayJst
                : CarbonImmutable::createFromFormat('Y-m-d', $toDate, 'Asia/Tokyo')->startOfDay();
        } catch (\Throwable) {
            return [null, ['date' => ['日期格式应为 YYYY-MM-DD']]];
        }
        if ($to->lt($from)) {
            $errors['date'][] = '结束日期不能早于开始日期';
        }
        if ($from->diffInDays($to) > 6) {
            $errors['date'][] = '日期范围上限 7 天（数据保留期）';
        }
        $fromTs = $from->timestamp;
        $toTs = $to->addDay()->timestamp; // exclusive

        // User filter: numeric = user id; otherwise email lookup
        // (exact first, then substring). Timeline mode requires the
        // filter to resolve to exactly one user.
        $userIds = null;
        $timelineUser = null;
        $userFilter = trim((string) $request->query('user', ''));
        if ($userFilter !== '') {
            if (ctype_digit($userFilter)) {
                $userIds = [(int) $userFilter];
            } else {
                $exact = DB::table('v2_user')->where('email', $userFilter)->pluck('id');
                // F-P-06-16: escape LIKE wildcards the same way the dest
                // keyword path below does, so a bare % cannot match every
                // user and bypass the minimum-keyword-length intent.
                $matched = $exact->isNotEmpty() ? $exact
                    : DB::table('v2_user')->where('email', 'like', '%' . addcslashes($userFilter, '%_\\') . '%')->pluck('id');
                $userIds = $matched->map(static fn ($id): int => (int) $id)->all();
                if ($userIds === []) {
                    $errors['user'][] = '未找到匹配的用户';
                }
            }
            if ($userIds !== null && count($userIds) === 1 && $errors === []) {
                $timelineUser = DB::table('v2_user')->where('id', $userIds[0])
                    ->first(['id', 'email', 'plan_id', 'expired_at']);
            }
        }

        // Destination keywords: comma separated OR, >= 3 chars each.
        // Prefix matches win; a keyword with no prefix match falls back
        // to a substring scan of the dictionary (SS6 guardrail).
        $destIds = null;
        $destFilter = trim((string) $request->query('dest', ''));
        if ($destFilter !== '') {
            $keywords = array_values(array_filter(array_map('trim', explode(',', $destFilter))));
            foreach ($keywords as $keyword) {
                if (mb_strlen($keyword) < 3) {
                    $errors['dest'][] = '目的地关键词至少 3 个字符';
                    break;
                }
            }
            if ($errors === []) {
                $destIds = [];
                foreach ($keywords as $keyword) {
                    $escaped = addcslashes($keyword, '%_\\');
                    $ids = DB::table('browse_dests')->where('dest', 'like', $escaped . '%')->pluck('id');
                    if ($ids->isEmpty()) {
                        $ids = DB::table('browse_dests')->where('dest', 'like', '%' . $escaped . '%')->pluck('id');
                    }
                    foreach ($ids as $id) {
                        $destIds[(int) $id] = true;
                    }
                }
                $destIds = array_keys($destIds);
            }
        }
        if ($errors !== []) {
            return [null, $errors];
        }

        $base = DB::table('browse_facts')
            ->join('browse_dests', 'browse_dests.id', '=', 'browse_facts.dest_id')
            ->leftJoin('v2_user', 'v2_user.id', '=', 'browse_facts.user_id')
            ->where('browse_facts.hour_ts', '>=', $fromTs)
            ->where('browse_facts.hour_ts', '<', $toTs);
        if ($userIds !== null) {
            $base->whereIn('browse_facts.user_id', $userIds);
        }
        if ($destIds !== null) {
            $base->whereIn('browse_facts.dest_id', $destIds === [] ? [0] : $destIds);
        }
        $select = [
            'browse_facts.user_id', 'browse_facts.hour_ts', 'browse_facts.first_off',
            'browse_facts.last_off',
            'browse_dests.dest', 'browse_dests.kind', 'v2_user.email',
        ];

        if ($timelineUser !== null) {
            // F-P-06-17: fetch one row past the limit so `truncated` only
            // reports true when a further row actually exists.
            $rows = $base->orderBy('browse_facts.hour_ts')->orderBy('browse_facts.first_off')
                ->limit(self::TIMELINE_LIMIT + 1)->get($select);
            $truncated = $rows->count() > self::TIMELINE_LIMIT;
            if ($truncated) {
                $rows = $rows->take(self::TIMELINE_LIMIT);
            }
            $days = [];
            foreach ($rows as $row) {
                $date = CarbonImmutable::createFromTimestamp((int) $row->hour_ts, 'UTC')
                    ->setTimezone('Asia/Tokyo')->format('Y-m-d');
                $days[$date]['rows'][] = $row;
                $days[$date]['dests'][(string) $row->dest] = true;
            }
            foreach ($days as &$day) {
                $day['distinct'] = count($day['dests']);
                unset($day['dests']);
            }
            unset($day);
            $planName = $timelineUser->plan_id
                ? DB::table('v2_plan')->where('id', $timelineUser->plan_id)->value('name')
                : null;

            return [[
                'mode' => 'timeline',
                'user' => $timelineUser,
                'plan_name' => $planName,
                'days' => $days,
                'truncated' => $truncated,
            ], []];
        }

        $total = (clone $base)->count();
        $page = max(1, (int) $request->query('page', 1));
        $rows = $base->orderByDesc('browse_facts.hour_ts')->orderByDesc('browse_facts.first_off')
            ->orderBy('browse_facts.user_id')->orderBy('browse_dests.dest')
            ->offset(($page - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE)->get($select);

        return [[
            'mode' => 'list',
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'page_size' => self::PAGE_SIZE,
        ], []];
    }

    private function auditView(Request $request, string $reason, array $result): void
    {
        if (!DatabaseSchema::hasTable('log3_access_audit')) {
            return;
        }
        DB::table('log3_access_audit')->insert([
            'actor_type' => 'admin',
            'actor_id' => (string) (auth()->id() ?? ''),
            'action' => 'view',
            'target_type' => 'browse_log',
            'target_id' => 'browse_log',
            'scope' => json_encode([
                'user' => (string) $request->query('user', ''),
                'dest' => (string) $request->query('dest', ''),
                'from' => (string) $request->query('from', ''),
                'to' => (string) $request->query('to', ''),
                'page' => (int) $request->query('page', 1),
                'mode' => $result['mode'],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'reason' => $reason,
            'created_at' => now('UTC')->toDateTimeString(),
        ]);
    }
}
