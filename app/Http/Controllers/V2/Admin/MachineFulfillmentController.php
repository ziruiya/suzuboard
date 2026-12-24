<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\MachineFulfillment;
use App\Models\MachineFulfillmentLog;
use App\Services\Machine\MachineFulfillmentService;
use App\Services\Machine\MachineNodeProvisioner;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Log;

/**
 * Business plans batch 3: the admin 「待处理订单」 surface for the
 * dedicated-VPS plan. The admin buys the VPS by hand, backfills its IP
 * and vendor facts here; provisioning, verification, delivery, SLA and
 * reclaim are system-driven (MachineFulfillmentService). Writes require
 * confirm=true and are fully logged on the fulfilment.
 */
class MachineFulfillmentController extends Controller
{
    public function __construct(private MachineFulfillmentService $service)
    {
    }

    /**
     * Static purchasing guidance shown on the page (D07).
     * FROZEN (R2-P3-049 / F-P-06-32): the cost cap / minimum spec / line
     * count below are live admin-facing guidance rendered by the
     * machine-fulfillment page, not dead commentary; stripping them to
     * remove the source fingerprint would degrade the operator surface.
     * Left as-is pending a separate fingerprint-scrub decision.
     */
    public const PURCHASE_HINTS = [
        'min_spec' => '最低规格：1 vCPU / 1 GiB 内存 / 10 GiB 磁盘 / 1 个公网 IPv4',
        'cost_cap' => '采购成本上限 ¥100/月；超过上限的地区暂停销售该地区整机（在套餐与地区上架时控制）',
        'flow' => '回填公网 IP 后系统自动预注册机器并生成安装命令；把命令粘贴到 VPS 执行，agent 连入后自动建组、建 3 条专线并验收交付',
    ];

    public function queue(Request $request)
    {
        $items = MachineFulfillment::with(['user:id,email', 'order:id,trade_no', 'plan:id,name'])
            ->whereNotIn('status', [MachineFulfillment::STATUS_CANCELLED, MachineFulfillment::STATUS_RECLAIMED])
            ->orderByRaw('sla_overdue desc, termination_review desc, delivery_deadline_at asc, id asc')
            ->get()
            ->map(fn(MachineFulfillment $f) => $this->row($f));
        return $this->success([
            'items' => $items,
            'purchase_hints' => self::PURCHASE_HINTS,
        ]);
    }

    public function show(Request $request, int $id)
    {
        $f = MachineFulfillment::with(['user:id,email', 'order:id,trade_no', 'plan:id,name', 'machine', 'group'])->find($id);
        if (!$f) {
            return $this->fail([404, 'Fulfilment not found']);
        }
        $data = $this->row($f);
        $data['vendor_instance_id'] = $f->vendor_instance_id;
        $data['vendor_name'] = $f->vendor_name;
        $data['purchase_note'] = $f->purchase_note;
        $data['admin_note'] = $f->admin_note;
        $data['verify_report'] = $f->verify_report ? json_decode($f->verify_report, true) : null;
        $data['reclaim_checklist'] = $this->reclaimChecklistForAdmin($f);
        $data['reclaim_steps'] = MachineFulfillment::RECLAIM_STEPS;
        $data['node_ids'] = $f->nodeIds();
        $data['machine'] = $f->machine ? [
            'id' => $f->machine->id,
            'name' => $f->machine->name,
            'is_active' => (bool) $f->machine->is_active,
            'last_seen_at' => $f->machine->last_seen_at,
        ] : null;
        // FROZEN (R2-P3-049 / F-P-06-33): installCommand() embeds the
        // machine token (verified in MachineNodeProvisioner: the command
        // carries --token <machine token>). The fulfilment flow pinned by
        // PURCHASE_HINTS and the admin page requires the admin to copy
        // this exact command onto the VPS, and the sibling Machine
        // surface returns the machine token in plaintext by design, so
        // redacting here would break delivery without closing the
        // exposure class. Left for chief-review adjudication (options:
        // keep, or move the command behind a dedicated audited reveal).
        $data['install_command'] = $f->machine
            ? MachineNodeProvisioner::installCommand($f->machine)
            : null;
        $data['logs'] = MachineFulfillmentLog::where('fulfillment_id', $f->id)
            ->orderBy('id')->get(['id', 'actor_type', 'actor_id', 'event', 'detail', 'created_at']);
        $data['purchase_hints'] = self::PURCHASE_HINTS;
        return $this->success($data);
    }

    public function startPurchase(Request $request, int $id)
    {
        return $this->mutate($request, $id, fn(MachineFulfillmentService $s, MachineFulfillment $f) => $s->startPurchase($f, $this->adminId($request)));
    }

    public function markBlocked(Request $request, int $id)
    {
        // F-P-06-29: every write entry validates its input at this gate;
        // format defence is not delegated to the service layer alone.
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        return $this->mutate($request, $id, fn(MachineFulfillmentService $s, MachineFulfillment $f) => $s->markBlocked($f, $validated['note'] ?? null, $this->adminId($request)));
    }

    public function backfillIp(Request $request, int $id)
    {
        $validated = $request->validate([
            'public_ip' => ['required', 'ip'],
            'vendor_instance_id' => ['nullable', 'string', 'max:128'],
            'vendor_name' => ['nullable', 'string', 'max:128'],
            'purchase_note' => ['nullable', 'string', 'max:2000'],
            'resource_expires_at' => ['nullable', 'date'],
        ]);
        return $this->mutate($request, $id, fn(MachineFulfillmentService $s, MachineFulfillment $f) => $s->backfillIp($f, [
            'public_ip' => $validated['public_ip'],
            'vendor_instance_id' => $validated['vendor_instance_id'] ?? null,
            'vendor_name' => $validated['vendor_name'] ?? null,
            'purchase_note' => $validated['purchase_note'] ?? null,
            'resource_expires_at' => $validated['resource_expires_at'] ?? null,
        ], $this->adminId($request)));
    }

    public function retryVerify(Request $request, int $id)
    {
        return $this->mutate($request, $id, fn(MachineFulfillmentService $s, MachineFulfillment $f) => $s->retryVerify($f, $this->adminId($request)));
    }

    public function suspend(Request $request, int $id)
    {
        return $this->mutate($request, $id, fn(MachineFulfillmentService $s, MachineFulfillment $f) => $s->suspend($f, $this->adminId($request)));
    }

    public function resume(Request $request, int $id)
    {
        return $this->mutate($request, $id, fn(MachineFulfillmentService $s, MachineFulfillment $f) => $s->resume($f, $this->adminId($request)));
    }

    public function reclaimStep(Request $request, int $id)
    {
        $validated = $request->validate([
            'step' => ['required', 'string', Rule::in(MachineFulfillment::RECLAIM_STEPS)],
            'note' => ['nullable', 'string', 'max:2000'],
            'vendor_name' => ['nullable', 'string', 'max:255'],
            'vendor_instance_id' => ['nullable', 'string', 'max:255'],
            'disposal_action' => ['nullable', 'string', 'max:255'],
            'disposal_confirmed_at' => ['nullable', 'date'],
            'fee_action' => ['nullable', 'string', 'max:255'],
            'fee_note' => ['nullable', 'string', 'max:2000'],
            'disposal_evidence_ref' => ['nullable', 'string', 'max:255'],
        ]);
        $evidence = collect($validated)->except(['step', 'note'])->all();
        return $this->mutate($request, $id, fn(MachineFulfillmentService $s, MachineFulfillment $f) => $s->reclaimStep(
            $f,
            (string) $validated['step'],
            $this->adminId($request),
            $validated['note'] ?? null,
            $evidence
        ));
    }

    public function recordLegacyAccessVerification(Request $request, int $id)
    {
        $verification = $request->validate([
            'checked_at' => ['required', 'date'],
            'method' => ['required', 'string', 'max:64'],
            'access_evidence_ref' => ['required', 'string', 'max:255'],
            'results' => ['required', 'array'],
            'results.*' => ['required', 'string', 'max:32'],
        ]);
        return $this->mutate($request, $id, fn(MachineFulfillmentService $s, MachineFulfillment $f) => $s->recordLegacyAccessVerification(
            $f,
            $verification,
            $this->adminId($request)
        ));
    }

    public function confirmRegionRetirement(Request $request, int $id)
    {
        $evidence = $request->validate([
            'vendor_name' => ['nullable', 'string', 'max:255'],
            'vendor_instance_id' => ['nullable', 'string', 'max:255'],
            'disposal_action' => ['nullable', 'string', 'max:255'],
            'disposal_confirmed_at' => ['nullable', 'date'],
            'fee_action' => ['nullable', 'string', 'max:255'],
            'disposal_evidence_ref' => ['nullable', 'string', 'max:255'],
        ]);
        return $this->mutate($request, $id, fn(MachineFulfillmentService $s, MachineFulfillment $f) => $s->confirmRegionRetirement(
            $f,
            $evidence,
            $this->adminId($request)
        ));
    }

    private function row(MachineFulfillment $f): array
    {
        $remaining = null;
        if ($f->isInFlight() && $f->delivery_deadline_at) {
            $remaining = now()->diffInSeconds($f->delivery_deadline_at, false);
        }
        return [
            'id' => $f->id,
            'order_id' => $f->order_id,
            'trade_no' => $f->order?->trade_no,
            'user_id' => $f->user_id,
            'user_email' => $f->user?->email,
            'plan_name' => $f->plan?->name,
            'region_code' => $f->region_code,
            'region_name' => $f->region_name,
            'status' => $f->status,
            'paid_at' => $f->paid_at?->toDateTimeString(),
            'delivery_deadline_at' => $f->delivery_deadline_at?->toDateTimeString(),
            'contract_deadline_at' => $f->contract_deadline_at?->toDateTimeString(),
            'contract_overdue' => (bool) $f->contract_overdue,
            'sla_remaining_seconds' => $remaining,
            'sla_overdue' => (bool) $f->sla_overdue,
            'termination_review' => (bool) $f->termination_review,
            'user_choice' => $f->user_choice,
            'public_ip' => $f->public_ip,
            'machine_id' => $f->machine_id,
            'machine_name' => $f->machine?->name,
            'resource_expires_at' => $f->resource_expires_at?->toDateTimeString(),
            'lease_expiring_soon' => $f->status === MachineFulfillment::STATUS_DELIVERED
                && $f->resource_expires_at && $f->resource_expires_at->lte(now()->addDays(7)),
            'delivered_at' => $f->delivered_at?->toDateTimeString(),
            'grace_until' => $f->grace_until?->toDateTimeString(),
        ];
    }

    private function reclaimChecklistForAdmin(MachineFulfillment $f): array
    {
        $checklist = (array) ($f->reclaim_checklist ?? []);
        $evidence = (array) ($checklist['_evidence'] ?? []);
        $revocation = $evidence['_revocation'] ?? null;
        if (is_array($revocation) && array_key_exists('pre_revocation_token', $revocation)) {
            $token = $revocation['pre_revocation_token'];
            if (is_string($token)) {
                $revocation['pre_revocation_token_hash'] = $revocation['pre_revocation_token_hash']
                    ?? hash('sha256', $token);
            }
            unset($revocation['pre_revocation_token']);
            $evidence['_revocation'] = $revocation;
            $checklist['_evidence'] = $evidence;
        }
        return $checklist;
    }

    private function mutate(Request $request, int $id, callable $fn)
    {
        if (!$request->boolean('confirm')) {
            return $this->fail([422, 'Write operations require confirm=true']);
        }
        $f = MachineFulfillment::find($id);
        if (!$f) {
            return $this->fail([404, 'Fulfilment not found']);
        }
        // F-P-06-31: writes are documented as fully logged on the
        // fulfilment, so an unattributable (null) actor must not write.
        if ($this->adminId($request) === null) {
            return $this->fail([401, 'Unauthenticated']);
        }
        try {
            $f = $fn($this->service, $f);
        } catch (\InvalidArgumentException $e) {
            return $this->fail([422, $e->getMessage()]);
        } catch (\Throwable $e) {
            // F-P-06-30: TypeErrors and database failures used to escape
            // as unlogged 500s; log them and answer with a controlled 500.
            Log::error('Machine fulfilment write failed', [
                'fulfilment_id' => $id,
                'admin_id' => $this->adminId($request),
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);
            return $this->fail([500, '操作失败']);
        }
        return $this->success($this->row($f->fresh()));
    }

    private function adminId(Request $request): ?int
    {
        return $request->user()?->id;
    }
}
