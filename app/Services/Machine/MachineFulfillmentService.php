<?php

namespace App\Services\Machine;

use App\Models\EnterpriseInventoryAlert;
use App\Models\EnterpriseInventoryKit;
use App\Models\MachineFulfillment;
use App\Models\MachineFulfillmentLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\Enterprise\EnterpriseGroupMembershipService;
use App\Services\Enterprise\EnterpriseInventoryService;
use App\Services\MachineAuthEpoch;
use App\Services\ServerService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Business plans batch 3 — dedicated-VPS fulfilment state machine
 * (finalised §3.1–3.4 as amended by D07/D08):
 *
 *   WAITING_PAYMENT → PAID_PENDING_PURCHASE → PURCHASING → WAITING_IP
 *   → WAITING_INSTALL → INSTALLING → VERIFYING → DELIVERED
 *   exceptions: PURCHASE_BLOCKED / INSTALL_FAILED is tracked via
 *   VERIFY_FAILED for the verify leg / SUSPENDED / GRACE_HELD /
 *   RECLAIM_PENDING / RECLAIMED / CANCELLED (unpaid orders only).
 *
 * SLA uses two clocks: the 3h internal target triggers T+90/T+150/T+180
 * internal escalation and a customer progress notice; the 72h contractual
 * deadline starts at payment confirmation and is never reset by internal
 * status, region switches, or a customer wait choice. 24h past the notice
 * (or past the extended deadline after a "wait" choice) without delivery
 * sends the fulfilment to termination review — an admin decision, never
 * an automatic refund: this flow has no refund branch at all (D08).
 *
 * Tier exclusivity (D06/D07): one account holds one business tier. The
 * old tier is only released once the new tier is actually delivered —
 * for the machine tier that happens in deliver(); for the port tier the
 * kit assignment in OrderService::open() is instantly ready, so the
 * machine side is superseded from there via supersedeActiveMachine().
 */
class MachineFulfillmentService
{
    public const DELIVERY_SLA_MINUTES = 180;
    public const CONTRACT_DELIVERY_HOURS = 72;
    public const GRACE_HOURS = 48;
    public const LAUNCH_CAP_SETTING = 'machine_fulfillment_launch_cap';

    public function __construct(
        private MachineNodeProvisioner $provisioner,
        private MachineNodeProbe $probe,
        private EnterpriseGroupMembershipService $membership,
        private MachineNotificationService $notifications,
    ) {
    }

    // ------------------------------------------------------------ checkout

    /**
     * Create the WAITING_PAYMENT fulfilment for a machine-plan order.
     * Renewals (an active fulfilment already exists for this user+plan)
     * do not create a second record: the region and machine carry over.
     */
    public function createForOrder(Order $order, Plan $plan, ?string $regionCode, User $user): MachineFulfillment
    {
        // SB-ER-005: renewal targeting excludes RECLAIM_PENDING (see
        // MachineFulfillment::RENEWAL_STATUSES) — a repurchase during
        // reclaim creates a fresh fulfilment instead of being folded
        // into the record being dismantled.
        return DB::transaction(function () use ($order, $plan, $user, $regionCode) {
            $lockedPlan = Plan::where('id', $plan->id)->lockForUpdate()->first();
            if (!$lockedPlan) {
                throw new \App\Exceptions\ApiException('Subscription plan does not exist');
            }
            // F-P-24-01: the renewal check must run INSIDE the
            // transaction, after the plan row lock serializes checkouts
            // for this plan. The previous transaction-external check
            // could not see a concurrent checkout's uncommitted
            // fulfilment, so two simultaneous orders for the same
            // user+plan could both pass it and create dual fulfilments
            // whenever the launch-cap count did not happen to cover it.
            $active = $this->renewalForUser((int) $user->id, (int) $lockedPlan->id, true);
            if ($active) {
                if (!$order->machine_region_code) {
                    $order->machine_region_code = $active->region_code;
                    $order->save();
                }
                return $active;
            }
            $code = MachineRegionCatalog::normalize($regionCode);
            if (!$code) {
                throw new \InvalidArgumentException('Please select a region for the dedicated-VPS plan');
            }
            $this->assertLaunchSlotAvailable((int) $lockedPlan->id, (int) $order->id, null);

            $fulfillment = MachineFulfillment::forceCreate([
                'order_id' => $order->id,
                'user_id' => $user->id,
                'plan_id' => $lockedPlan->id,
                'region_code' => $code,
                'region_name' => MachineRegionCatalog::name($code),
                'status' => MachineFulfillment::STATUS_WAITING_PAYMENT,
            ]);
            MachineFulfillmentLog::record($fulfillment->id, 'fulfillment.created', 'region ' . $code, MachineFulfillmentLog::ACTOR_USER, (int) $user->id);
            return $fulfillment;
        });
    }

    public function launchCap(): int
    {
        return (int) admin_setting(self::LAUNCH_CAP_SETTING, 1);
    }

    public function activeForUser(int $userId, ?int $planId = null): ?MachineFulfillment
    {
        return MachineFulfillment::where('user_id', $userId)
            ->when($planId, fn($q) => $q->where('plan_id', $planId))
            ->whereIn('status', MachineFulfillment::ACTIVE_STATUSES)
            ->orderByDesc('id')
            ->first();
    }

    /** The fulfilment a new purchase would renew (SB-ER-005). */
    public function renewalForUser(int $userId, ?int $planId = null, bool $lock = false): ?MachineFulfillment
    {
        return MachineFulfillment::where('user_id', $userId)
            ->when($planId, fn($q) => $q->where('plan_id', $planId))
            ->whereIn('status', MachineFulfillment::RENEWAL_STATUSES)
            ->orderByDesc('id')
            ->when($lock, fn($q) => $q->lockForUpdate())
            ->first();
    }

    public function forOrder(int $orderId): ?MachineFulfillment
    {
        return MachineFulfillment::where('order_id', $orderId)->first();
    }

    // ------------------------------------------------------------ paid/open

    /**
     * Runs inside OrderService::open()'s transaction, after buyByPeriod()
     * wrote the plan template group. Advances a freshly paid fulfilment
     * and — crucially for renewals — restores the dedicated machine group
     * that buyByPeriod() just overwrote.
     */
    public function assignWithinOpen(Order $order, User $user, Plan $plan): ?MachineFulfillment
    {
        $fulfillment = $this->forOrder((int) $order->id) ?? $this->renewalForUser((int) $user->id, (int) $plan->id);
        if (!$fulfillment) {
            return null;
        }
        if ($fulfillment->region_switch_pending) {
            throw new \InvalidArgumentException('region switch retirement is pending');
        }
        $seedMachineId = $fulfillment->machine_id ? (int) $fulfillment->machine_id : null;
        if ($seedMachineId) {
            ServerMachine::whereKey($seedMachineId)->lockForUpdate()->first();
        }
        $fulfillment = MachineFulfillment::whereKey($fulfillment->id)->lockForUpdate()->firstOrFail();
        if ($seedMachineId !== ($fulfillment->machine_id ? (int) $fulfillment->machine_id : null)) {
            throw new \RuntimeException('fulfilment machine binding changed under lock; retry');
        }
        if ($fulfillment->region_switch_pending) {
            throw new \InvalidArgumentException('region switch retirement is pending');
        }

        if ($fulfillment->status === MachineFulfillment::STATUS_WAITING_PAYMENT) {
            $this->markPaid($fulfillment, $order);
        } elseif ($fulfillment->status === MachineFulfillment::STATUS_DELIVERED && $fulfillment->group_id) {
            // Renewal: keep machine / nodes / group / subscription untouched.
            $user->group_id = $fulfillment->group_id;
            MachineFulfillmentLog::record($fulfillment->id, 'fulfillment.renewed', 'group restored on renewal');
        } elseif ($fulfillment->status === MachineFulfillment::STATUS_GRACE_HELD && $fulfillment->group_id) {
            // Renewal inside the 48h retention window restores delivery.
            $fulfillment->status = MachineFulfillment::STATUS_DELIVERED;
            $fulfillment->grace_until = null;
            $fulfillment->save();
            $user->group_id = $fulfillment->group_id;
            $user->machine_fulfillment_id = $fulfillment->id;
            $this->membership->addGroupToVipServers((int) $fulfillment->group_id);
            $this->restoreDedicatedNodeGrants($fulfillment);
            MachineFulfillmentLog::record($fulfillment->id, 'fulfillment.restored', 'renewed during grace; delivery restored');
        }

        return $fulfillment;
    }

    /** Post-commit hook for OrderService::cancel(). */
    public function cancelForOrder(Order $order): void
    {
        // F-P-24-02: re-read under a row lock inside a transaction and
        // re-check the status on the locked row (the same discipline
        // markPaid() already uses). The previous unlocked check-then-save
        // could overwrite a fulfilment that markPaid() had concurrently
        // advanced to PAID_PENDING_PURCHASE, silently cancelling a PAID
        // fulfilment in a flow that has no refund branch.
        DB::transaction(function () use ($order) {
            $seed = $this->forOrder((int) $order->id);
            if (!$seed) {
                return;
            }
            $fulfillment = MachineFulfillment::whereKey($seed->id)->lockForUpdate()->firstOrFail();
            if ($fulfillment->status !== MachineFulfillment::STATUS_WAITING_PAYMENT) {
                return;
            }
            $fulfillment->status = MachineFulfillment::STATUS_CANCELLED;
            $fulfillment->save();
            MachineFulfillmentLog::record($fulfillment->id, 'fulfillment.cancelled', 'unpaid order cancelled');
        });
    }

    private function markPaid(MachineFulfillment $fulfillment, Order $order): bool
    {
        return DB::transaction(function () use ($fulfillment, $order) {
            $plan = Plan::where('id', $fulfillment->plan_id)->lockForUpdate()->first();
            if (!$plan) {
                throw new \App\Exceptions\ApiException('Subscription plan does not exist');
            }
            $fulfillment = MachineFulfillment::whereKey($fulfillment->id)->lockForUpdate()->firstOrFail();
            if ($fulfillment->status !== MachineFulfillment::STATUS_WAITING_PAYMENT) {
                return false;
            }
            if (!$this->assertLaunchSlotAvailable((int) $plan->id, null, (int) $fulfillment->id)) {
                $message = "fulfilment #{$fulfillment->id} remained WAITING_PAYMENT because the machine launch cap is occupied";
                MachineFulfillmentLog::record($fulfillment->id, 'fulfillment.launch_cap_blocked', $message);
                $this->adminAlert('machine_launch_cap_blocked', $message);
                return false;
            }
            $paidAt = $order->paid_at ? Carbon::createFromTimestamp((int) $order->paid_at) : now();
            $fulfillment->paid_at = $paidAt;
            $fulfillment->delivery_deadline_at = $paidAt->copy()->addMinutes(self::DELIVERY_SLA_MINUTES);
            $fulfillment->contract_deadline_at = $paidAt->copy()->addHours(self::CONTRACT_DELIVERY_HOURS);
            $fulfillment->contract_overdue = false;
            $fulfillment->contract_notice_at = null;
            $fulfillment->status = MachineFulfillment::STATUS_PAID_PENDING_PURCHASE;
            $fulfillment->save();
            MachineFulfillmentLog::record($fulfillment->id, 'fulfillment.paid', 'internal target ' . $fulfillment->delivery_deadline_at . '; contract deadline ' . $fulfillment->contract_deadline_at);
            return true;
        });
    }

    /**
     * Caller holds the plan row lock, serializing checkouts and paid transitions.
     * Returns false only when a positive cap is occupied.
     */
    private function assertLaunchSlotAvailable(int $planId, ?int $orderId, ?int $fulfillmentId): bool
    {
        $cap = $this->launchCap();
        if ($cap <= 0) {
            return true;
        }
        $occupied = MachineFulfillment::where('plan_id', $planId)
            ->whereIn('status', MachineFulfillment::LAUNCH_SLOT_STATUSES)
            ->when($orderId !== null, fn($query) => $query->where('order_id', '!=', $orderId))
            ->when($fulfillmentId !== null, fn($query) => $query->where('id', '!=', $fulfillmentId))
            ->count();
        if ($occupied >= $cap) {
            if ($orderId !== null) {
                throw new \App\Exceptions\ApiException('专属整机套餐首发期间同时仅接受一笔订单，请稍后再试');
            }
            return false;
        }
        return true;
    }

    // ------------------------------------------------------------ admin flow

    public function startPurchase(MachineFulfillment $f, ?int $adminId = null): MachineFulfillment
    {
        $this->assertStatus($f, [MachineFulfillment::STATUS_PAID_PENDING_PURCHASE, MachineFulfillment::STATUS_PURCHASE_BLOCKED]);
        if ($f->region_switch_pending) {
            throw new \InvalidArgumentException('region switch retirement is pending');
        }
        return DB::transaction(function () use ($f, $adminId) {
            $seed = MachineFulfillment::whereKey($f->id)->firstOrFail();
            if ($seed->machine_id) {
                ServerMachine::whereKey($seed->machine_id)->lockForUpdate()->first();
            }
            $locked = MachineFulfillment::whereKey($seed->id)->lockForUpdate()->firstOrFail();
            if ((int) ($seed->machine_id ?? 0) !== (int) ($locked->machine_id ?? 0)) {
                throw new \RuntimeException('fulfilment machine binding changed under lock; retry');
            }
            if ($locked->region_switch_pending) {
                throw new \InvalidArgumentException('region switch retirement is pending');
            }
            $this->assertStatus($locked, [MachineFulfillment::STATUS_PAID_PENDING_PURCHASE, MachineFulfillment::STATUS_PURCHASE_BLOCKED]);
            return $this->transition($locked, MachineFulfillment::STATUS_PURCHASING, 'fulfillment.purchasing', null, $adminId);
        });
    }

    public function markBlocked(MachineFulfillment $f, ?string $note, ?int $adminId = null): MachineFulfillment
    {
        $this->assertStatus($f, MachineFulfillment::IN_FLIGHT_STATUSES);
        // D-P1-17 (same shape as the tick reclaim race): the caller's
        // instance may be stale by the time the transition runs. Re-read
        // under a row lock inside a transaction and re-check the status
        // on the locked row, so a fulfilment that concurrently moved out
        // of the in-flight set is never dragged into PURCHASE_BLOCKED.
        return DB::transaction(function () use ($f, $note, $adminId) {
            $locked = MachineFulfillment::whereKey($f->id)->lockForUpdate()->firstOrFail();
            $this->assertStatus($locked, MachineFulfillment::IN_FLIGHT_STATUSES);
            if ($note) {
                $locked->admin_note = $note;
            }
            return $this->transition($locked, MachineFulfillment::STATUS_PURCHASE_BLOCKED, 'fulfillment.purchase_blocked', $note, $adminId);
        });
    }

    /**
     * Backfill the bought VPS (public IP + vendor facts), then provision:
     * WAITING_IP records the backfill, provisioning immediately follows
     * and lands the fulfilment in WAITING_INSTALL with the machine,
     * group and three nodes created.
     */
    public function backfillIp(MachineFulfillment $f, array $data, ?int $adminId = null): MachineFulfillment
    {
        $this->assertStatus($f, [
            MachineFulfillment::STATUS_PAID_PENDING_PURCHASE,
            MachineFulfillment::STATUS_PURCHASING,
            MachineFulfillment::STATUS_PURCHASE_BLOCKED,
            MachineFulfillment::STATUS_WAITING_IP,
        ]);
        if ($f->region_switch_pending) {
            throw new \InvalidArgumentException('region switch retirement is pending');
        }
        $ip = trim((string) ($data['public_ip'] ?? ''));
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new \InvalidArgumentException('public_ip must be a valid IP address');
        }
        return DB::transaction(function () use ($f, $data, $ip, $adminId) {
            $seed = MachineFulfillment::whereKey($f->id)->firstOrFail();
            if ($seed->machine_id) {
                ServerMachine::whereKey($seed->machine_id)->lockForUpdate()->first();
            }
            $locked = MachineFulfillment::whereKey($seed->id)->lockForUpdate()->firstOrFail();
            if ((int) ($seed->machine_id ?? 0) !== (int) ($locked->machine_id ?? 0)) {
                throw new \RuntimeException('fulfilment machine binding changed under lock; retry');
            }
            if ($locked->region_switch_pending) {
                throw new \InvalidArgumentException('region switch retirement is pending');
            }
            $this->assertStatus($locked, [
                MachineFulfillment::STATUS_PAID_PENDING_PURCHASE,
                MachineFulfillment::STATUS_PURCHASING,
                MachineFulfillment::STATUS_PURCHASE_BLOCKED,
                MachineFulfillment::STATUS_WAITING_IP,
            ]);
            $locked->public_ip = $ip;
            $locked->vendor_instance_id = $data['vendor_instance_id'] ?? null;
            $locked->vendor_name = $data['vendor_name'] ?? null;
            $locked->purchase_note = $data['purchase_note'] ?? null;
            $locked->resource_expires_at = $data['resource_expires_at'] ?? null;
            $locked->save();
            $this->transition($locked, MachineFulfillment::STATUS_WAITING_IP, 'fulfillment.ip_backfilled', $ip, $adminId);
            $this->provisioner->provision($locked);
            return $this->transition($locked->fresh(), MachineFulfillment::STATUS_WAITING_INSTALL, 'fulfillment.provisioned', 'machine + group + 3 nodes created', $adminId);
        });
    }

    /** Admin-triggered verification retry (also used by the tick). */
    public function retryVerify(MachineFulfillment $f, ?int $adminId = null): MachineFulfillment
    {
        $this->assertStatus($f, [MachineFulfillment::STATUS_VERIFY_FAILED, MachineFulfillment::STATUS_WAITING_INSTALL, MachineFulfillment::STATUS_INSTALLING]);
        if ($f->region_switch_pending) {
            throw new \InvalidArgumentException('region switch retirement is pending');
        }
        return DB::transaction(function () use ($f, $adminId) {
            $seed = MachineFulfillment::whereKey($f->id)->firstOrFail();
            if ($seed->machine_id) {
                ServerMachine::whereKey($seed->machine_id)->lockForUpdate()->first();
            }
            $locked = MachineFulfillment::whereKey($seed->id)->lockForUpdate()->firstOrFail();
            if ((int) ($seed->machine_id ?? 0) !== (int) ($locked->machine_id ?? 0)) {
                throw new \RuntimeException('fulfilment machine binding changed under lock; retry');
            }
            if ($locked->region_switch_pending) {
                throw new \InvalidArgumentException('region switch retirement is pending');
            }
            $this->assertStatus($locked, [MachineFulfillment::STATUS_VERIFY_FAILED, MachineFulfillment::STATUS_WAITING_INSTALL, MachineFulfillment::STATUS_INSTALLING]);
            return $this->runVerification($locked);
        });
    }

    public function suspend(MachineFulfillment $f, ?int $adminId = null): MachineFulfillment
    {
        $this->assertStatus($f, [MachineFulfillment::STATUS_DELIVERED]);
        if ($f->region_switch_pending) {
            throw new \InvalidArgumentException('region switch retirement is pending');
        }
        DB::transaction(function () use ($f, $adminId) {
            $seed = MachineFulfillment::whereKey($f->id)->firstOrFail();
            if ($seed->machine_id) {
                ServerMachine::whereKey($seed->machine_id)->lockForUpdate()->first();
            }
            $locked = MachineFulfillment::whereKey($seed->id)->lockForUpdate()->firstOrFail();
            if ((int) ($seed->machine_id ?? 0) !== (int) ($locked->machine_id ?? 0)) {
                throw new \RuntimeException('fulfilment machine binding changed under lock; retry');
            }
            if ($locked->region_switch_pending) {
                throw new \InvalidArgumentException('region switch retirement is pending');
            }
            $this->assertStatus($locked, [MachineFulfillment::STATUS_DELIVERED]);
            $this->stopEntitlement($locked);
            $this->transition($locked, MachineFulfillment::STATUS_SUSPENDED, 'fulfillment.suspended', null, $adminId);
        });
        return $f->fresh();
    }

    public function resume(MachineFulfillment $f, ?int $adminId = null): MachineFulfillment
    {
        $this->assertStatus($f, [MachineFulfillment::STATUS_SUSPENDED]);
        if ($f->region_switch_pending) {
            throw new \InvalidArgumentException('region switch retirement is pending');
        }
        DB::transaction(function () use ($f, $adminId) {
            $seed = MachineFulfillment::whereKey($f->id)->firstOrFail();
            if ($seed->machine_id) {
                ServerMachine::whereKey($seed->machine_id)->lockForUpdate()->first();
            }
            $locked = MachineFulfillment::whereKey($seed->id)->lockForUpdate()->firstOrFail();
            if ((int) ($seed->machine_id ?? 0) !== (int) ($locked->machine_id ?? 0)) {
                throw new \RuntimeException('fulfilment machine binding changed under lock; retry');
            }
            if ($locked->region_switch_pending) {
                throw new \InvalidArgumentException('region switch retirement is pending');
            }
            $this->assertStatus($locked, [MachineFulfillment::STATUS_SUSPENDED]);
            $user = User::whereKey($locked->user_id)->lockForUpdate()->firstOrFail();
            if ($user->expired_at !== null && $user->expired_at < time()) {
                throw new \InvalidArgumentException('user subscription has expired; cannot resume');
            }
            $user->group_id = $locked->group_id;
            $user->machine_fulfillment_id = $locked->id;
            $user->save();
            $this->membership->addGroupToVipServers((int) $locked->group_id);
            $this->restoreDedicatedNodeGrants($locked);
            $this->transition($locked, MachineFulfillment::STATUS_DELIVERED, 'fulfillment.resumed', null, $adminId);
        });
        return $f->fresh();
    }

    /**
     * SB-ER-002: stopEntitlement() strips the dedicated group from
     * EVERY server carrying it — including the fulfilment's three
     * dedicated nodes, whose only grant it is. The VIP-side restore
     * (addGroupToVipServers) never reaches those nodes, so a resumed /
     * grace-restored machine came back DELIVERED with its dedicated
     * lines invisible. Re-grant the group to the three nodes here.
     * Must be called inside a DB transaction (membership contract).
     */
    private function restoreDedicatedNodeGrants(MachineFulfillment $f): void
    {
        if (!$f->group_id) {
            return;
        }
        $ids = $f->nodeIds();
        if ($ids) {
            $this->membership->addGroupToServers((int) $f->group_id, $ids);
        }
    }

    // ------------------------------------------------------------ verify + deliver

    /**
     * INSTALLING detection + verification + delivery. A fulfilment in
     * WAITING_INSTALL whose machine has heartbeated since provisioning
     * moves to INSTALLING and is verified in the same pass.
     */
    public function detectInstallAndVerify(MachineFulfillment $f): MachineFulfillment
    {
        // F-P-24-03: claim the WAITING_INSTALL -> INSTALLING transition
        // under a row lock with a status re-check on the locked row, so
        // two concurrent passes (tick + retryVerify) cannot both enter
        // the verification leg for the same fulfilment.
        $claimed = DB::transaction(function () use ($f) {
            $locked = MachineFulfillment::whereKey($f->id)->lockForUpdate()->first();
            if (!$locked || $locked->status !== MachineFulfillment::STATUS_WAITING_INSTALL || !$locked->machine_id) {
                return null;
            }
            $machine = ServerMachine::find($locked->machine_id);
            if (!$machine || !$machine->last_seen_at || !$locked->provisioned_at) {
                return null;
            }
            if ((int) $machine->last_seen_at < $locked->provisioned_at->timestamp) {
                return null;
            }
            return $this->transition($locked, MachineFulfillment::STATUS_INSTALLING, 'fulfillment.installing', 'agent heartbeat received');
        });
        if (!$claimed) {
            return $f->fresh() ?? $f;
        }
        return $this->runVerification($claimed->fresh());
    }

    public function runVerification(MachineFulfillment $f): MachineFulfillment
    {
        // F-P-24-03: claim the verification leg under a row lock. Only
        // a fulfilment still awaiting verification (WAITING_INSTALL /
        // INSTALLING / VERIFY_FAILED) may enter; a row already
        // VERIFYING (concurrent leg in progress) or DELIVERED (leg
        // already completed) is returned untouched, so verification —
        // and with it delivery and the delivered notification — can
        // never run twice for the same fulfilment.
        $claimed = DB::transaction(function () use ($f) {
            $locked = MachineFulfillment::whereKey($f->id)->lockForUpdate()->first();
            if (!$locked || !in_array($locked->status, [
                MachineFulfillment::STATUS_WAITING_INSTALL,
                MachineFulfillment::STATUS_INSTALLING,
                MachineFulfillment::STATUS_VERIFY_FAILED,
            ], true)) {
                return null;
            }
            return $this->transition($locked, MachineFulfillment::STATUS_VERIFYING, 'fulfillment.verifying', null);
        });
        if (!$claimed) {
            return $f->fresh() ?? $f;
        }
        $f = $claimed->fresh();

        $report = [];
        $machine = $f->machine_id ? ServerMachine::find($f->machine_id) : null;
        $report['machine_online'] = $machine && $machine->last_seen_at && (int) $machine->last_seen_at >= now()->subMinutes(5)->timestamp;

        $nodes = Server::whereIn('id', $f->nodeIds())->get();
        $report['nodes_present'] = $nodes->count() === 3
            && $nodes->every(fn(Server $s) => (int) $s->machine_id === (int) $f->machine_id && $s->enabled);
        foreach (['reality' => $f->reality_server_id, 'ss1' => $f->ss1_server_id, 'sw1' => $f->sw1_server_id] as $role => $serverId) {
            $node = $nodes->firstWhere('id', $serverId);
            $report['tcp_' . $role] = $node && $f->public_ip
                ? $this->probe->tcpReachable((string) $f->public_ip, (int) $node->server_port)
                : false;
        }

        // SB-ER-010: TCP reachability says nothing about whether the
        // two TLS lines can ever obtain a certificate. Delivery now
        // also requires each TLS node's cert_config to carry a
        // complete DNS-01 credential set (provider / dns_env / email);
        // an incomplete set parks the fulfilment at VERIFY_FAILED with
        // the failing leg named in the report instead of delivering a
        // line that can never come up.
        foreach (['ss1' => $f->ss1_server_id, 'sw1' => $f->sw1_server_id] as $role => $serverId) {
            $node = $nodes->firstWhere('id', $serverId);
            $report['cert_source_' . $role] = $node
                ? \App\Services\CertCredentialReference::isComplete($node->cert_config)
                : false;
        }

        // Subscription visibility is checked the way delivery will render
        // it: an account inside the dedicated group must see exactly the
        // three dedicated nodes (the buyer's own group is only swapped at
        // deliver(), so probe with a synthetic group member).
        $member = new User();
        $member->group_id = $f->group_id;
        $member->uuid = (string) \Illuminate\Support\Str::uuid();
        $visible = $this->availableServerIds($member);
        $report['subscription_visible'] = count(array_intersect($f->nodeIds(), $visible)) === 3;

        // Isolation: an account outside the dedicated group must not see
        // the three dedicated nodes.
        $plan = Plan::find($f->plan_id);
        $outsider = new User();
        $outsider->group_id = $plan?->group_id;
        $outsider->uuid = (string) \Illuminate\Support\Str::uuid();
        $outsiderVisible = $this->availableServerIds($outsider);
        $report['isolation'] = count(array_intersect($f->nodeIds(), $outsiderVisible)) === 0;

        // F-P-24-03: persist the report only if the locked row is
        // still the VERIFYING row this leg claimed; a concurrent actor
        // that moved the fulfilment on (e.g. delivered it) wins and
        // this leg must not overwrite its state or re-deliver.
        $ok = !in_array(false, $report, true);
        $settled = DB::transaction(function () use ($f, $report) {
            $locked = MachineFulfillment::whereKey($f->id)->lockForUpdate()->first();
            if (!$locked || $locked->status !== MachineFulfillment::STATUS_VERIFYING) {
                return null;
            }
            $locked->verify_report = json_encode($report);
            $locked->verified_at = now();
            $locked->save();
            return $locked;
        });
        if (!$settled) {
            return $f->fresh() ?? $f;
        }
        $f = $settled;
        if (!$ok) {
            return DB::transaction(function () use ($f, $report) {
                $locked = MachineFulfillment::whereKey($f->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== MachineFulfillment::STATUS_VERIFYING) {
                    return $locked;
                }
                return $this->transition($locked, MachineFulfillment::STATUS_VERIFY_FAILED, 'fulfillment.verify_failed', json_encode($report));
            });
        }
        return $this->deliver($f);
    }

    private function availableServerIds(User $user): array
    {
        $servers = ServerService::getAvailableServers($user);
        return collect($servers)->map(fn($s) => (int) (is_array($s) ? $s['id'] : $s->id))->all();
    }

    /**
     * DELIVERED means the customer can actually use the lines: group swap
     * and VIP grant happen here, never earlier. If the customer still
     * holds the port tier, its kit is released into grace only now
     * (D06: the old tier is never stripped before the new one is ready).
     */
    public function deliver(MachineFulfillment $f): MachineFulfillment
    {
        $transitioned = false;
        DB::transaction(function () use ($f, &$transitioned) {
            $seed = MachineFulfillment::whereKey($f->id)->firstOrFail();
            if ($seed->machine_id) {
                ServerMachine::whereKey($seed->machine_id)->lockForUpdate()->first();
            }
            $f = MachineFulfillment::whereKey($seed->id)->lockForUpdate()->firstOrFail();
            if ((int) ($seed->machine_id ?? 0) !== (int) ($f->machine_id ?? 0)) {
                throw new \RuntimeException('fulfilment machine binding changed under lock; retry');
            }
            if ($f->region_switch_pending) {
                throw new \InvalidArgumentException('region switch retirement is pending');
            }
            // F-P-24-03: re-check the status on the locked row. Only a
            // fulfilment in VERIFYING (the leg runVerification claimed)
            // may be delivered; an already-DELIVERED row must never be
            // transitioned to DELIVERED a second time (delivered_at
            // overwrite + duplicate delivered notification).
            $this->assertStatus($f, [MachineFulfillment::STATUS_VERIFYING]);
            $user = User::lockForUpdate()->find($f->user_id);
            if (!$user) {
                throw new \RuntimeException('fulfilment user missing');
            }
            if ($user->enterprise_kit_id) {
                $this->releaseKitForTierSwitch($user);
            }
            $user->group_id = $f->group_id;
            $user->machine_fulfillment_id = $f->id;
            $user->save();
            $this->membership->addGroupToVipServers((int) $f->group_id);
            $f->delivered_at = now();
            $this->transition($f, MachineFulfillment::STATUS_DELIVERED, 'fulfillment.delivered', 'group + VIP granted');
            $transitioned = true;
        });
        $fresh = $f->fresh();
        if ($transitioned) {
            $this->notifications->delivered($fresh);
        }
        return $fresh;
    }

    private function releaseKitForTierSwitch(User $user): void
    {
        $kit = EnterpriseInventoryKit::lockForUpdate()->find($user->enterprise_kit_id);
        if (!$kit || !in_array($kit->status, [EnterpriseInventoryKit::STATUS_ASSIGNED, EnterpriseInventoryKit::STATUS_ASSIGNED_LEGACY], true)) {
            $user->enterprise_kit_id = null;
            return;
        }
        $kit->grace_until = now()->addDays(7);
        $kit->save();
        app(EnterpriseInventoryService::class)->transitionInLock(
            $kit,
            EnterpriseInventoryKit::STATUS_GRACE_HELD,
            'kit.tier_switch',
            'customer switched to the dedicated-VPS tier; kit released into grace'
        );
        $user->enterprise_kit_id = null;
    }

    /**
     * Called from OrderService::open() when a port-tier (kit) assignment
     * has just completed for a customer whose machine tier is DELIVERED:
     * the kit is instantly usable, so the switch completes and the
     * machine enters its 48h retention window.
     */
    public function supersedeActiveMachine(User $user, string $reason): void
    {
        $f = MachineFulfillment::where('user_id', $user->id)
            ->where('status', MachineFulfillment::STATUS_DELIVERED)
            ->orderByDesc('id')
            ->first();
        if (!$f) {
            return;
        }
        DB::transaction(function () use ($f, $reason) {
            // F-P-24-05: re-read under a row lock and re-check the
            // status on the locked row (D-P1-17 discipline). A stale
            // selected instance must not drag a fulfilment that a
            // concurrent tick/open() path restored or delivered back
            // into GRACE_HELD and strip its entitlement.
            $locked = MachineFulfillment::whereKey($f->id)->lockForUpdate()->first();
            if (!$locked || $locked->status !== MachineFulfillment::STATUS_DELIVERED) {
                return;
            }
            $this->stopEntitlement($locked);
            $locked->grace_until = now()->addHours(self::GRACE_HOURS);
            $locked->save();
            $this->transition($locked, MachineFulfillment::STATUS_GRACE_HELD, 'fulfillment.superseded', $reason);
        });
    }

    // ------------------------------------------------------------ expiry + reclaim

    /** Remove the customer's access to the dedicated group + VIP grant. */
    private function stopEntitlement(MachineFulfillment $f): void
    {
        if ($f->group_id) {
            $this->membership->removeGroupFromVipServers((int) $f->group_id);
        }
        $user = User::lockForUpdate()->find($f->user_id);
        if ($user && (int) $user->group_id === (int) $f->group_id) {
            $plan = Plan::find($f->plan_id);
            $user->group_id = $plan?->group_id;
            $user->save();
        }
    }

    private function beginGrace(MachineFulfillment $f, Carbon $graceUntil, string $event, string $detail): void
    {
        DB::transaction(function () use ($f, $graceUntil, $event, $detail) {
            // F-P-24-05: same locked re-check as supersedeActiveMachine
            // — beginGrace is only ever entered for a DELIVERED
            // fulfilment (tick expiry path); if the locked row has
            // concurrently been restored/moved on, leave it untouched
            // instead of forcing it into GRACE_HELD via a stale
            // instance and stripping its entitlement.
            $locked = MachineFulfillment::whereKey($f->id)->lockForUpdate()->first();
            if (!$locked || $locked->status !== MachineFulfillment::STATUS_DELIVERED) {
                return;
            }
            $this->stopEntitlement($locked);
            $locked->grace_until = $graceUntil;
            $locked->save();
            $this->transition($locked, MachineFulfillment::STATUS_GRACE_HELD, $event, $detail);
        });
    }

    /** One reclaim checklist step (admin-driven, strictly in order). */
    public function missingReclaimEvidence(MachineFulfillment $f): array
    {
        $evidence = (array) (($f->reclaim_checklist ?? [])['_evidence'] ?? []);

        return array_values(array_filter(
            MachineFulfillment::RECLAIM_EVIDENCE_KEYS,
            fn(string $key) => empty($evidence[$key])
        ));
    }

    public function invalidReclaimEvidence(MachineFulfillment $f): array
    {
        $checklist = (array) ($f->reclaim_checklist ?? []);
        $evidence = (array) ($checklist['_evidence'] ?? []);
        $invalid = [];
        $revocation = $evidence['_revocation'] ?? null;

        if (!isset($evidence['f02b_legacy_access_revoked']) || !is_array($evidence['f02b_legacy_access_revoked'])) {
            $invalid[] = 'f02b';
        } else {
            $record = $evidence['f02b_legacy_access_revoked'];
            if (!is_array($revocation)
                || !array_key_exists('by', $record)
                || $record['by'] === null
                || $record['by'] === ''
                || $this->legacyAccessVerificationProblems($f, $record, $revocation)) {
                $invalid[] = 'f02b';
            }
        }

        foreach ([
            'f02e_vendor_disposal' => ['disposal_evidence_ref'],
            'f02f_fee_termination' => ['fee_action'],
            'f02g_vendor_record' => ['disposal_evidence_ref'],
        ] as $key => $fields) {
            $record = $evidence[$key] ?? null;
            $valid = is_array($record);
            if ($key === 'f02e_vendor_disposal') {
                $valid = $valid
                    && (
                        (is_string($record['disposal_evidence_ref'] ?? null) && trim((string) $record['disposal_evidence_ref']) !== '')
                        || (is_string($record['fee_evidence_ref'] ?? null) && trim((string) $record['fee_evidence_ref']) !== '')
                    )
                    && in_array($record['disposal_action'] ?? null, ['stopped', 'destroyed'], true);
            } elseif ($key === 'f02f_fee_termination') {
                $valid = $valid
                    && in_array($record['fee_action'] ?? null, ['auto_renew_cancelled', 'contract_terminated', 'prepaid_no_renewal'], true)
                    && is_string($record['fee_evidence_ref'] ?? null)
                    && trim((string) $record['fee_evidence_ref']) !== '';
            } elseif ($key === 'f02g_vendor_record') {
                $valid = $valid
                    && is_string($record['disposal_evidence_ref'] ?? null)
                    && trim((string) $record['disposal_evidence_ref']) !== '';
            }
            if (!$valid) {
                $invalid[] = $key;
            }
        }
        return array_values(array_unique($invalid));
    }

    public function reclaimStep(
        MachineFulfillment $f,
        string $step,
        ?int $adminId = null,
        ?string $note = null,
        ?array $evidence = null
    ): MachineFulfillment
    {
        return DB::transaction(fn() => $this->reclaimStepInTransaction($f, $step, $adminId, $note, $evidence));
    }

    private function reclaimStepInTransaction(
        MachineFulfillment $f,
        string $step,
        ?int $adminId,
        ?string $note,
        ?array $evidence
    ): MachineFulfillment
    {
        $seed = MachineFulfillment::whereKey($f->id)->firstOrFail();
        if ($seed->machine_id) {
            ServerMachine::whereKey($seed->machine_id)->lockForUpdate()->first();
        }
        $f = MachineFulfillment::whereKey($seed->id)->lockForUpdate()->firstOrFail();
        if ((int) ($seed->machine_id ?? 0) !== (int) ($f->machine_id ?? 0)) {
            throw new \RuntimeException('fulfilment machine binding changed under lock; retry');
        }
        $this->assertStatus($f, [MachineFulfillment::STATUS_RECLAIM_PENDING, MachineFulfillment::STATUS_GRACE_HELD]);
        if ($f->status === MachineFulfillment::STATUS_GRACE_HELD) {
            $this->moveToReclaimPending($f);
            $f = $f->fresh();
        }
        $checklist = $f->reclaim_checklist ?? [];
        $steps = MachineFulfillment::RECLAIM_STEPS;
        $idx = array_search($step, $steps, true);
        if ($idx === false) {
            throw new \InvalidArgumentException('unknown reclaim step: ' . $step);
        }
        if ($step === 'reclaim_recorded') {
            $missing = $this->missingReclaimEvidence($f);
            $invalid = $this->invalidReclaimEvidence($f);
            if ($missing || $invalid) {
                $parts = [];
                if ($missing) {
                    $parts[] = 'missing reclaim evidence: ' . implode(', ', $missing);
                }
                if ($invalid) {
                    $parts[] = 'invalid reclaim evidence: ' . implode(', ', $invalid);
                }
                throw new \InvalidArgumentException(implode('; ', $parts));
            }
        }
        foreach (array_slice($steps, 0, $idx) as $prior) {
            if (empty($checklist[$prior]['done'])) {
                throw new \InvalidArgumentException('reclaim step out of order: ' . $prior . ' is not done');
            }
        }

        $evidenceRecords = (array) ($checklist['_evidence'] ?? []);
        if ($step === 'token_and_grants_revoked') {
            $machine = $f->machine_id ? ServerMachine::find($f->machine_id) : null;
            $oldToken = $machine?->token;
            if ($machine) {
                MachineAuthEpoch::update($machine->id, [
                    'token' => ServerMachine::generateToken(),
                    'is_active' => false,
                ]);
            }
            Server::whereIn('id', $f->nodeIds())->update(['enabled' => false, 'show' => false]);
            if ($f->group_id) {
                $this->membership->removeGroupFromVipServers((int) $f->group_id);
            }
            $groupCleaned = !$f->group_id
                || !Server::whereJsonContains('group_ids', (string) $f->group_id)->exists();
            if (!$groupCleaned) {
                throw new \InvalidArgumentException('reclaim verification failed: fulfilment group grant remains');
            }
            $user = User::find($f->user_id);
            $availableIds = $user
                ? collect(ServerService::getAvailableServers($user))
                    ->map(fn($server) => (int) (is_array($server) ? $server['id'] : $server->id))
                    ->all()
                : [];
            $nodeIds = $f->nodeIds();
            $subscriptionExcluded = !array_intersect($nodeIds, $availableIds);
            if (!$subscriptionExcluded) {
                throw new \InvalidArgumentException('reclaim verification failed: fulfilment nodes remain in the user subscription');
            }
            $machine = $machine?->fresh();
            $nodeFacts = Server::whereIn('id', $nodeIds)->get(['id', 'enabled', 'show'])
                ->mapWithKeys(fn(Server $node) => [(int) $node->id => [
                    'enabled' => (bool) $node->enabled,
                    'show' => (bool) $node->show,
                ]])->all();
            $accessRevoked = count($nodeFacts) === count($nodeIds)
                && collect($nodeFacts)->every(fn(array $facts) => !$facts['enabled'] && !$facts['show'])
                && $machine !== null
                && !(bool) $machine->is_active
                && $oldToken !== null
                && $machine->token !== $oldToken;
            if (!$accessRevoked) {
                throw new \InvalidArgumentException('reclaim verification failed: legacy node access, machine activity, or token rotation remains incomplete');
            }
            $at = now()->toDateTimeString();
            $evidenceRecords['f02c_token_rotated'] = [
                'at' => $at,
                'by' => $adminId,
                'machine_id' => $machine->id,
                'token_rotated' => true,
            ];
            $evidenceRecords['f02d_grants_cleaned'] = [
                'at' => $at,
                'by' => $adminId,
                'group_id' => $f->group_id ? (int) $f->group_id : null,
                'removed' => $groupCleaned,
            ];
            $evidenceRecords['f02a_subscription_excluded'] = [
                'at' => $at,
                'by' => $adminId,
                'node_ids' => $nodeIds,
                'available_node_ids' => array_values(array_intersect($nodeIds, $availableIds)),
                'verified' => true,
            ];
            $evidenceRecords['_revocation'] = [
                'revoked_at' => $at,
                'machine_id' => (int) $machine->id,
                'token_rotated_at' => $at,
                'pre_revocation_token_hash' => hash('sha256', $oldToken),
            ];
            unset($evidenceRecords['f02b_legacy_access_revoked']);
        }

        if ($step === 'vps_confirmed_stopped') {
            $data = $evidence ?? [];
            $sharedRef = isset($data['fee_evidence_ref'])
                ? $data['fee_evidence_ref']
                : ($data['disposal_evidence_ref'] ?? null);
            $required = [
                'vendor_name' => is_string($data['vendor_name'] ?? null) && trim($data['vendor_name']) !== '',
                'vendor_instance_id' => is_string($data['vendor_instance_id'] ?? null) && trim($data['vendor_instance_id']) !== '',
                'disposal_action' => in_array($data['disposal_action'] ?? null, ['stopped', 'destroyed'], true),
                'disposal_confirmed_at' => is_string($data['disposal_confirmed_at'] ?? null) && trim($data['disposal_confirmed_at']) !== '',
                'fee_action' => in_array($data['fee_action'] ?? null, ['auto_renew_cancelled', 'contract_terminated', 'prepaid_no_renewal'], true),
                'fee_note' => array_key_exists('fee_note', $data) && is_string($data['fee_note']),
                'disposal_evidence_ref' => is_string($sharedRef) && trim($sharedRef) !== '',
            ];
            $problems = array_keys(array_filter($required, fn(bool $valid) => !$valid));
            if ($required['disposal_confirmed_at']) {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/', $data['disposal_confirmed_at'])) {
                    $problems[] = 'disposal_confirmed_at';
                } else {
                    try {
                        Carbon::parse($data['disposal_confirmed_at']);
                    } catch (\Throwable) {
                        $problems[] = 'disposal_confirmed_at';
                    }
                }
            }
            if (isset($data['vendor_name']) && is_string($data['vendor_name']) && trim($data['vendor_name']) !== ''
                && trim($data['vendor_name']) !== trim((string) $f->vendor_name)) {
                $problems[] = 'vendor_name mismatch';
            }
            if (isset($data['vendor_instance_id']) && is_string($data['vendor_instance_id']) && trim($data['vendor_instance_id']) !== ''
                && trim($data['vendor_instance_id']) !== trim((string) $f->vendor_instance_id)) {
                $problems[] = 'vendor_instance_id mismatch';
            }
            if ($problems) {
                throw new \InvalidArgumentException('missing or invalid reclaim evidence fields: ' . implode(', ', array_unique($problems)));
            }
            $at = now()->toDateTimeString();
            $evidenceRecords['f02e_vendor_disposal'] = [
                'at' => $at,
                'by' => $adminId,
                'vendor_name' => trim($data['vendor_name']),
                'vendor_instance_id' => trim($data['vendor_instance_id']),
                'disposal_action' => $data['disposal_action'],
                'disposal_confirmed_at' => Carbon::parse($data['disposal_confirmed_at'])->toDateTimeString(),
                'disposal_evidence_ref' => trim($sharedRef),
            ];
            $evidenceRecords['f02f_fee_termination'] = [
                'at' => $at,
                'by' => $adminId,
                'fee_action' => $data['fee_action'],
                'fee_note' => $data['fee_note'],
                'fee_evidence_ref' => trim($sharedRef),
            ];
            $evidenceRecords['f02g_vendor_record'] = [
                'at' => $at,
                'by' => $adminId,
                'vendor_name' => trim($data['vendor_name']),
                'vendor_instance_id' => trim($data['vendor_instance_id']),
                'disposal_confirmed_at' => Carbon::parse($data['disposal_confirmed_at'])->toDateTimeString(),
                'confirmed_by_admin_id' => $adminId,
                'complete' => true,
                'disposal_evidence_ref' => trim($sharedRef),
            ];
        }

        $checklist[$step] = ['done' => true, 'at' => now()->toDateTimeString(), 'by' => $adminId, 'note' => $note];
        if ($evidenceRecords) {
            $checklist['_evidence'] = $evidenceRecords;
        }
        $f->reclaim_checklist = $checklist;
        $f->save();
        MachineFulfillmentLog::record($f->id, 'fulfillment.reclaim_step', $step, MachineFulfillmentLog::ACTOR_ADMIN, $adminId);

        if ($step === 'reclaim_recorded') {
            $user = User::find($f->user_id);
            if ($user && (int) $user->machine_fulfillment_id === (int) $f->id) {
                $user->machine_fulfillment_id = null;
                $user->save();
            }
            $f->reclaimed_at = now();
            $this->transition($f, MachineFulfillment::STATUS_RECLAIMED, 'fulfillment.reclaimed', null, $adminId);
        }
        return $f->fresh();
    }

    public function recordLegacyAccessVerification(
        MachineFulfillment $f,
        array $verification,
        ?int $adminId = null
    ): MachineFulfillment
    {
        return DB::transaction(function () use ($f, $verification, $adminId) {
            $seed = MachineFulfillment::whereKey($f->id)->firstOrFail();
            if ($seed->machine_id) {
                ServerMachine::whereKey($seed->machine_id)->lockForUpdate()->first();
            }
            $locked = MachineFulfillment::whereKey($seed->id)->lockForUpdate()->firstOrFail();
            if ((int) ($seed->machine_id ?? 0) !== (int) ($locked->machine_id ?? 0)) {
                throw new \RuntimeException('fulfilment machine binding changed under lock; retry');
            }
            $this->assertStatus($locked, [MachineFulfillment::STATUS_RECLAIM_PENDING]);

            $checklist = (array) ($locked->reclaim_checklist ?? []);
            $evidence = (array) ($checklist['_evidence'] ?? []);
            $revocation = $evidence['_revocation'] ?? null;
            $problems = [];
            if (!is_array($revocation)
                || !is_string($revocation['revoked_at'] ?? null)
                || trim((string) $revocation['revoked_at']) === '') {
                $problems[] = '_revocation';
            }

            $checkedAt = $verification['checked_at'] ?? null;
            $method = $verification['method'] ?? null;
            $accessRef = $verification['access_evidence_ref'] ?? null;
            $results = $verification['results'] ?? null;
            if (!is_string($checkedAt) || trim($checkedAt) === '') {
                $problems[] = 'checked_at';
            }
            if (!is_string($method) || trim($method) === '') {
                $problems[] = 'method';
            }
            if (!is_string($accessRef) || trim($accessRef) === '') {
                $problems[] = 'access_evidence_ref';
            }
            if (!is_array($results)) {
                $problems[] = 'results';
            } else {
                $expected = $locked->nodeIds();
                $actual = array_map('intval', array_keys($results));
                sort($expected);
                sort($actual);
                if ($expected !== $actual) {
                    $problems[] = 'wrong node set';
                }
                foreach ($results as $result) {
                    if ($result !== 'denied') {
                        $problems[] = 'every result must be denied';
                        break;
                    }
                }
            }
            $verificationRecord = [
                'by' => $adminId,
                'verification' => [
                    'checked_at' => $checkedAt,
                    'method' => $method,
                    'access_evidence_ref' => $accessRef,
                    'results' => $results,
                ],
            ];
            if (is_array($revocation)) {
                $problems = array_merge(
                    $problems,
                    $this->legacyAccessVerificationProblems($locked, $verificationRecord, $revocation)
                );
            }
            if ($problems) {
                throw new \InvalidArgumentException('invalid legacy access verification: ' . implode(', ', array_unique($problems)));
            }

            $machine = $locked->machine_id ? ServerMachine::find($locked->machine_id) : null;
            $nodeFacts = Server::whereIn('id', $locked->nodeIds())->get(['id', 'enabled', 'show'])
                ->mapWithKeys(fn(Server $node) => [(int) $node->id => [
                    'enabled' => (bool) $node->enabled,
                    'show' => (bool) $node->show,
                ]])->all();
            $evidenceRecords = (array) ($checklist['_evidence'] ?? []);
            $evidenceRecords['f02b_legacy_access_revoked'] = [
                'at' => now()->toDateTimeString(),
                'by' => $adminId,
                'checked_facts' => [
                    'nodes' => $nodeFacts,
                    'machine_is_active' => $machine ? (bool) $machine->is_active : false,
                    'token_rotated' => true,
                ],
                'verification' => [
                    'checked_at' => $checkedAt,
                    'method' => trim($method),
                    'access_evidence_ref' => trim($accessRef),
                    'results' => $results,
                ],
            ];
            $checklist['_evidence'] = $evidenceRecords;
            $locked->reclaim_checklist = $checklist;
            $locked->save();
            MachineFulfillmentLog::record($locked->id, 'fulfillment.legacy_access_verified', 'legacy access verification recorded', MachineFulfillmentLog::ACTOR_ADMIN, $adminId);
            return $locked;
        });
    }

    /**
     * Re-check the revocation facts rather than trusting a previously saved
     * verification record, both when recording f02b and at final reclaim.
     */
    private function legacyAccessVerificationProblems(
        MachineFulfillment $f,
        array $record,
        array $revocation
    ): array {
        $problems = [];
        $verification = $record['verification'] ?? null;
        if (!is_array($verification)
            || !is_string($verification['checked_at'] ?? null)
            || trim($verification['checked_at']) === ''
            || !is_string($verification['access_evidence_ref'] ?? null)
            || trim($verification['access_evidence_ref']) === ''
            || !is_string($verification['method'] ?? null)
            || trim($verification['method']) === ''
            || !isset($verification['results'])
            || !is_array($verification['results'])) {
            return ['verification'];
        }

        $revokedAt = null;
        $checkedAt = null;
        try {
            if (!is_string($revocation['revoked_at'] ?? null) || trim($revocation['revoked_at']) === '') {
                throw new \InvalidArgumentException('missing revocation timestamp');
            }
            $revokedAt = Carbon::parse($revocation['revoked_at']);
            $checkedAt = Carbon::parse($verification['checked_at']);
        } catch (\Throwable) {
            $problems[] = 'invalid revocation or checked_at timestamp';
        }
        if ($revokedAt && $checkedAt) {
            if ($checkedAt->lt($revokedAt)) {
                $problems[] = 'checked_at before revoked_at';
            }
            if ($checkedAt->gt(now())) {
                $problems[] = 'checked_at is in the future';
            }
        }

        $machineId = $f->machine_id;
        $boundMachineId = $revocation['machine_id'] ?? null;
        $machine = $machineId
            ? ServerMachine::query()->useWritePdo()->find($machineId)
            : null;
        if (!$machine
            || !is_numeric($boundMachineId)
            || (int) $boundMachineId !== (int) $machineId) {
            $problems[] = 'revocation machine binding mismatch';
        }

        $rotation = ((array) (($f->reclaim_checklist ?? [])['_evidence'] ?? []))['f02c_token_rotated'] ?? null;
        $rotationHash = $revocation['pre_revocation_token_hash'] ?? null;
        if (!is_array($rotation)
            || !is_numeric($rotation['machine_id'] ?? null)
            || (int) $rotation['machine_id'] !== (int) $machineId
            || ($rotation['token_rotated'] ?? false) !== true
            || !$machine
            || !is_string($rotationHash)
            || !preg_match('/\A[a-f0-9]{64}\z/i', $rotationHash)
            || hash_equals($rotationHash, hash('sha256', (string) $machine->token))) {
            $problems[] = 'token rotation is not valid for the bound machine';
        }
        if ($machine && (bool) $machine->is_active) {
            $problems[] = 'machine is still active';
        }

        $nodeIds = $f->nodeIds();
        $nodeFacts = Server::whereIn('id', $nodeIds)->get(['id', 'enabled', 'show']);
        if ($nodeFacts->count() !== count($nodeIds)
            || $nodeFacts->contains(fn(Server $node) => (bool) $node->enabled || (bool) $node->show)) {
            $problems[] = 'legacy nodes are not all disabled';
        }

        $expected = $nodeIds;
        $actual = array_map('intval', array_keys($verification['results']));
        sort($expected);
        sort($actual);
        if ($expected !== $actual
            || count(array_filter($verification['results'], fn($result) => $result === 'denied')) !== count($verification['results'])) {
            $problems[] = 'legacy access results are invalid';
        }

        return $problems;
    }

    /**
     * D-P1-17: the caller (tick) selected this row as GRACE_HELD without a
     * lock; a concurrent renewal (assignWithinOpen) may have restored it
     * to DELIVERED in the meantime. Re-read under a row lock inside a
     * transaction and only transition if the locked row is still
     * GRACE_HELD — a row that already moved is skipped, never reclaimed.
     * Returns whether the transition happened.
     */
    private function moveToReclaimPending(MachineFulfillment $f): bool
    {
        return DB::transaction(function () use ($f) {
            $locked = MachineFulfillment::whereKey($f->id)->lockForUpdate()->first();
            if (!$locked || $locked->status !== MachineFulfillment::STATUS_GRACE_HELD) {
                return false;
            }
            $checklist = $locked->reclaim_checklist ?? [];
            $checklist['entitlement_stopped'] = ['done' => true, 'at' => now()->toDateTimeString(), 'by' => null, 'note' => 'auto: entitlement stopped at grace'];
            $checklist['retention_elapsed'] = ['done' => true, 'at' => now()->toDateTimeString(), 'by' => null, 'note' => 'auto: 48h retention elapsed'];
            $locked->reclaim_checklist = $checklist;
            $locked->save();
            $this->transition($locked, MachineFulfillment::STATUS_RECLAIM_PENDING, 'fulfillment.reclaim_pending', 'retention elapsed');
            $f->status = $locked->status;
            $f->reclaim_checklist = $locked->reclaim_checklist;

            return true;
        });
    }

    // ------------------------------------------------------------ customer choice

    /** The customer's answer to the internal-target progress notice (two choices only). */
    public function recordUserChoice(MachineFulfillment $f, User $user, string $choice, ?string $newRegion = null): MachineFulfillment
    {
        if ((int) $f->user_id !== (int) $user->id) {
            throw new \InvalidArgumentException('fulfilment does not belong to this user');
        }
        if ($f->region_switch_pending) {
            throw new \InvalidArgumentException('region switch retirement is pending');
        }
        if (!$f->sla_overdue || !$f->isInFlight()) {
            throw new \InvalidArgumentException('fulfilment is not awaiting a choice');
        }
        if ($choice === MachineFulfillment::CHOICE_WAIT_ORIGINAL) {
            DB::transaction(function () use ($f, $user, $choice) {
                $seed = MachineFulfillment::whereKey($f->id)->firstOrFail();
                if ($seed->machine_id) {
                    ServerMachine::whereKey($seed->machine_id)->lockForUpdate()->first();
                }
                $locked = MachineFulfillment::whereKey($seed->id)->lockForUpdate()->firstOrFail();
                if ((int) ($seed->machine_id ?? 0) !== (int) ($locked->machine_id ?? 0)) {
                    throw new \RuntimeException('fulfilment machine binding changed under lock; retry');
                }
                if ($locked->region_switch_pending) {
                    throw new \InvalidArgumentException('region switch retirement is pending');
                }
                if ((int) $locked->user_id !== (int) $user->id || !$locked->sla_overdue || !$locked->isInFlight()) {
                    throw new \InvalidArgumentException('fulfilment is no longer awaiting this choice');
                }
                $locked->user_choice = $choice;
                $locked->user_choice_at = now();
                $locked->extended_deadline_at = now()->addHours(24);
                $locked->save();
                MachineFulfillmentLog::record($locked->id, 'fulfillment.choice_wait', 'customer keeps waiting for the original region (+24h)', MachineFulfillmentLog::ACTOR_USER, (int) $user->id);
                $this->adminAlert('machine_choice_wait', "Fulfilment #{$locked->id} (user {$locked->user_id}): customer chose to keep waiting for region {$locked->region_code}; extended deadline {$locked->extended_deadline_at}");
            });
        } elseif ($choice === MachineFulfillment::CHOICE_SWITCH_REGION) {
            if ($f->region_switch_pending) {
                throw new \InvalidArgumentException('region switch retirement is already pending');
            }
            $code = MachineRegionCatalog::normalize($newRegion);
            if (!$code || $code === $f->region_code) {
                throw new \InvalidArgumentException('a different, valid region is required to switch');
            }
            $from = $f->region_code;
            DB::transaction(function () use ($f, $user, $choice, $code, &$from) {
                $seed = MachineFulfillment::whereKey($f->id)->firstOrFail();
                if ($seed->machine_id) {
                    ServerMachine::whereKey($seed->machine_id)->lockForUpdate()->first();
                }
                $locked = MachineFulfillment::whereKey($seed->id)->lockForUpdate()->firstOrFail();
                if ((int) ($seed->machine_id ?? 0) !== (int) ($locked->machine_id ?? 0)) {
                    throw new \RuntimeException('fulfilment machine binding changed under lock; retry');
                }
                if ($locked->region_switch_pending) {
                    throw new \InvalidArgumentException('region switch retirement is pending');
                }
                if (!$locked
                    || (int) $locked->user_id !== (int) $user->id
                    || !$locked->sla_overdue
                    || !$locked->isInFlight()
                    || $locked->region_code === $code) {
                    throw new \InvalidArgumentException('fulfilment is no longer awaiting this choice');
                }
                $from = $locked->region_code;
                $hasExternal = $locked->machine_id !== null || $locked->vendor_instance_id !== null;
                if ($hasExternal) {
                    $oldMachineId = $locked->machine_id ? (int) $locked->machine_id : null;
                    $retired = array_map('intval', (array) ($locked->retired_machine_ids ?? []));
                    if ($oldMachineId !== null && !in_array($oldMachineId, $retired, true)) {
                        $retired[] = $oldMachineId;
                    }
                    $locked->retired_machine_ids = array_values(array_unique($retired));
                    $checklist = (array) ($locked->reclaim_checklist ?? []);
                    $checklist['_region_retirement'] = [
                        'machine_id' => $oldMachineId,
                        'node_ids' => $locked->nodeIds(),
                        'group_id' => $locked->group_id ? (int) $locked->group_id : null,
                        'vendor_name' => $locked->vendor_name,
                        'vendor_instance_id' => $locked->vendor_instance_id,
                        'requested_at' => now()->toDateTimeString(),
                        'new_region_code' => $code,
                    ];
                    $locked->reclaim_checklist = $checklist;
                    $locked->machine_id = null;
                    $locked->group_id = null;
                    $locked->reality_server_id = null;
                    $locked->ss1_server_id = null;
                    $locked->sw1_server_id = null;
                    $locked->public_ip = null;
                    $locked->vendor_instance_id = null;
                    $locked->vendor_name = null;
                    $locked->resource_expires_at = null;
                    $locked->provisioned_at = null;
                    $locked->verified_at = null;
                    $locked->verify_report = null;
                    $locked->region_switch_pending = true;
                    $locked->pending_region_code = $code;
                    $locked->user_choice = $choice;
                    $locked->user_choice_at = now();
                    $locked->status = MachineFulfillment::STATUS_PURCHASE_BLOCKED;
                    if (!$locked->save()) {
                        throw new \RuntimeException('failed to persist pending region retirement');
                    }
                    MachineFulfillmentLog::record($locked->id, 'fulfillment.region_switch_pending_retirement', "old external resource {$oldMachineId} awaits admin retirement; switch target {$code}", MachineFulfillmentLog::ACTOR_USER, (int) $user->id);
                } else {
                    $locked->region_code = $code;
                    $locked->region_name = MachineRegionCatalog::name($code);
                    $locked->user_choice = $choice;
                    $locked->user_choice_at = now();
                    $this->resetInternalSlaClock($locked);
                    $locked->status = MachineFulfillment::STATUS_PAID_PENDING_PURCHASE;
                    if (!$locked->save()) {
                        throw new \RuntimeException('failed to persist region switch');
                    }
                    MachineFulfillmentLog::record($locked->id, 'fulfillment.choice_switch', "customer switched region {$from} -> {$code}; internal target restarted; contract deadline unchanged", MachineFulfillmentLog::ACTOR_USER, (int) $user->id);
                }
            });
            $this->adminAlert('machine_choice_switch', "Fulfilment #{$f->id} (user {$f->user_id}): customer switched region {$from} -> {$code}");
        } else {
            throw new \InvalidArgumentException('unknown choice: ' . $choice);
        }
        return $f->fresh();
    }

    public function confirmRegionRetirement(MachineFulfillment $f, array $evidence, ?int $adminId = null): MachineFulfillment
    {
        return DB::transaction(function () use ($f, $evidence, $adminId) {
            $seed = MachineFulfillment::whereKey($f->id)->firstOrFail();
            $seedSnapshot = (array) (($seed->reclaim_checklist ?? [])['_region_retirement'] ?? []);
            if (empty($seedSnapshot)) {
                throw new \InvalidArgumentException('region retirement snapshot is missing');
            }
            if (!empty($seedSnapshot['machine_id'])) {
                ServerMachine::whereKey((int) $seedSnapshot['machine_id'])->lockForUpdate()->first();
            }
            $locked = MachineFulfillment::whereKey($seed->id)->lockForUpdate()->firstOrFail();
            if (!$locked->region_switch_pending) {
                throw new \InvalidArgumentException('region switch retirement is not pending');
            }
            $snapshot = (array) (($locked->reclaim_checklist ?? [])['_region_retirement'] ?? []);
            if (empty($snapshot)) {
                throw new \InvalidArgumentException('region retirement snapshot is missing');
            }
            foreach (['machine_id', 'node_ids', 'group_id', 'vendor_name', 'vendor_instance_id', 'new_region_code'] as $field) {
                if (($seedSnapshot[$field] ?? null) !== ($snapshot[$field] ?? null)) {
                    throw new \RuntimeException('region retirement snapshot changed under lock; retry');
                }
            }
            if (!empty($snapshot['machine_id'])) {
                ServerMachine::whereKey((int) $snapshot['machine_id'])->lockForUpdate()->first();
            }
            $problems = [];
            $required = [
                'vendor_name',
                'vendor_instance_id',
                'disposal_action',
                'disposal_confirmed_at',
                'fee_action',
                'disposal_evidence_ref',
            ];
            foreach ($required as $field) {
                if (!array_key_exists($field, $evidence) || $evidence[$field] === null || $evidence[$field] === '') {
                    $problems[] = $field;
                }
            }
            if (($evidence['vendor_name'] ?? null) !== ($snapshot['vendor_name'] ?? null)) {
                $problems[] = 'vendor_name mismatch';
            }
            if (($evidence['vendor_instance_id'] ?? null) !== ($snapshot['vendor_instance_id'] ?? null)) {
                $problems[] = 'vendor_instance_id mismatch';
            }
            if (!in_array($evidence['disposal_action'] ?? null, ['stopped', 'destroyed'], true)) {
                $problems[] = 'invalid disposal_action';
            }
            if (!in_array($evidence['fee_action'] ?? null, ['auto_renew_cancelled', 'contract_terminated', 'prepaid_no_renewal'], true)) {
                $problems[] = 'invalid fee_action';
            }
            if (!is_string($evidence['disposal_confirmed_at'] ?? null) || trim((string) $evidence['disposal_confirmed_at']) === '') {
                $problems[] = 'disposal_confirmed_at';
            }
            if (!is_string($evidence['disposal_evidence_ref'] ?? null) || trim((string) $evidence['disposal_evidence_ref']) === '') {
                $problems[] = 'disposal_evidence_ref';
            }
            if ($problems) {
                throw new \InvalidArgumentException('invalid region retirement evidence: ' . implode(', ', array_unique($problems)));
            }

            $snapshot['evidence'] = $evidence;
            $checklist = (array) ($locked->reclaim_checklist ?? []);
            $checklist['_region_retirement'] = $snapshot;
            $locked->reclaim_checklist = $checklist;

            $oldMachineId = !empty($snapshot['machine_id']) ? (int) $snapshot['machine_id'] : null;
            if ($oldMachineId) {
                $oldMachine = ServerMachine::whereKey($oldMachineId)->lockForUpdate()->first();
                if ($oldMachine) {
                    MachineAuthEpoch::update($oldMachine->id, [
                        'token' => ServerMachine::generateToken(),
                        'is_active' => false,
                    ]);
                }
            }
            $oldNodeIds = array_map('intval', (array) ($snapshot['node_ids'] ?? []));
            if ($oldNodeIds) {
                Server::whereIn('id', $oldNodeIds)->update(['enabled' => false, 'show' => false]);
            }
            $oldGroupId = !empty($snapshot['group_id']) ? (int) $snapshot['group_id'] : null;
            if ($oldGroupId) {
                $this->membership->removeGroupFromVipServers($oldGroupId);
            }
            MachineFulfillmentLog::record($locked->id, 'fulfillment.region_teardown', 'provisioned resources revoked for confirmed region retirement');

            $locked->region_switch_pending = false;
            $locked->region_code = $locked->pending_region_code;
            $locked->region_name = MachineRegionCatalog::name((string) $locked->pending_region_code);
            $locked->pending_region_code = null;
            $locked->status = MachineFulfillment::STATUS_PAID_PENDING_PURCHASE;
            $this->resetInternalSlaClock($locked);
            if (!$locked->save()) {
                throw new \RuntimeException('failed to confirm region retirement');
            }
            MachineFulfillmentLog::record($locked->id, 'fulfillment.region_retirement_confirmed', 'external old resource retired; switch complete', MachineFulfillmentLog::ACTOR_ADMIN, $adminId);
            return $locked;
        });
    }

    // ------------------------------------------------------------ tick

    /** All time-driven processing; run every few minutes by the scheduler. */
    public function tick(): array
    {
        $stats = ['paid_synced' => 0, 'installed' => 0, 'sla' => 0, 'expired' => 0, 'reclaim_pending' => 0, 'lease_alerts' => 0];

        // Safety net: a paid order whose open() hook did not run still
        // advances its fulfilment.
        MachineFulfillment::where('status', MachineFulfillment::STATUS_WAITING_PAYMENT)->get()
            ->each(function (MachineFulfillment $f) use (&$stats) {
                $order = Order::find($f->order_id);
                if ($order && in_array((int) $order->status, [Order::STATUS_PROCESSING, Order::STATUS_COMPLETED], true)) {
                    if ($this->markPaid($f, $order)) {
                        $stats['paid_synced']++;
                    }
                }
            });

        MachineFulfillment::where('status', MachineFulfillment::STATUS_WAITING_INSTALL)->get()
            ->each(function (MachineFulfillment $f) use (&$stats) {
                $before = $f->status;
                $this->detectInstallAndVerify($f);
                if ($f->fresh()->status !== $before) {
                    $stats['installed']++;
                }
            });

        MachineFulfillment::whereIn('status', MachineFulfillment::IN_FLIGHT_STATUSES)->get()
            ->each(function (MachineFulfillment $f) use (&$stats) {
                if ($this->slaTick($f)) {
                    $stats['sla']++;
                }
            });

        // Expiry: entitlement stops at once, VPS retained 48h.
        MachineFulfillment::where('status', MachineFulfillment::STATUS_DELIVERED)->get()
            ->each(function (MachineFulfillment $f) use (&$stats) {
                $user = User::find($f->user_id);
                if ($user && (int) $user->plan_id === (int) $f->plan_id && $user->expired_at !== null && $user->expired_at < time()) {
                    $this->beginGrace($f, Carbon::createFromTimestamp((int) $user->expired_at)->addHours(self::GRACE_HOURS), 'fulfillment.expired', 'subscription expired; 48h retention started');
                    $stats['expired']++;
                }
            });

        MachineFulfillment::where('status', MachineFulfillment::STATUS_GRACE_HELD)
            ->whereNotNull('grace_until')->where('grace_until', '<', now())->get()
            ->each(function (MachineFulfillment $f) use (&$stats) {
                // Port-tier kits in grace belong to the enterprise lifecycle;
                // only machine fulfilments are reclaimed here.
                // D-P1-17: count only rows actually transitioned; a row a
                // concurrent renewal restored to DELIVERED is skipped.
                if ($this->moveToReclaimPending($f)) {
                    $stats['reclaim_pending']++;
                }
            });

        // Vendor lease reminders for delivered machines.
        MachineFulfillment::where('status', MachineFulfillment::STATUS_DELIVERED)
            ->whereNotNull('resource_expires_at')
            ->where('resource_expires_at', '<=', now()->addDays(7))
            ->get()
            ->each(function (MachineFulfillment $f) use (&$stats) {
                if ($f->lease_alert_at && $f->lease_alert_at->gt(now()->subDay())) {
                    return;
                }
                $this->adminAlert('machine_lease_expiring', "Fulfilment #{$f->id}: vendor VPS lease expires at {$f->resource_expires_at}; renew the lease together with the subscription");
                $f->lease_alert_at = now();
                $f->save();
                $stats['lease_alerts']++;
            });

        return $stats;
    }

    /** SLA stages for one in-flight fulfilment. Returns true if anything fired. */
    private function slaTick(MachineFulfillment $f): bool
    {
        return DB::transaction(function () use ($f) {
            $f = MachineFulfillment::whereKey($f->id)->lockForUpdate()->firstOrFail();
            if (!$f->isInFlight()) {
                return false;
            }

            $fired = false;
            $now = now();

            if ($f->delivery_deadline_at) {
                $base = $f->delivery_deadline_at->copy()->subMinutes(self::DELIVERY_SLA_MINUTES);
                // T+90: not yet installing → remind the admin.
                if ((int) $f->sla_stage < 1 && $now->gte($base->copy()->addMinutes(90))
                    && !in_array($f->status, [MachineFulfillment::STATUS_INSTALLING, MachineFulfillment::STATUS_VERIFYING], true)) {
                    $f->sla_stage = 1;
                    $f->save();
                    $this->adminAlert('machine_sla_90', "Fulfilment #{$f->id} (user {$f->user_id}, region {$f->region_code}) has not reached installation 90 minutes after payment");
                    MachineFulfillmentLog::record($f->id, 'fulfillment.sla_90', 'admin reminded');
                    $fired = true;
                }
                // T+150: still undelivered → high-priority alert.
                if ((int) $f->sla_stage < 2 && $now->gte($base->copy()->addMinutes(150))) {
                    $f->sla_stage = 2;
                    $f->save();
                    $this->adminAlert('machine_sla_150', "HIGH PRIORITY: fulfilment #{$f->id} (user {$f->user_id}, region {$f->region_code}) is still undelivered 150 minutes after payment");
                    MachineFulfillmentLog::record($f->id, 'fulfillment.sla_150', 'high-priority alert raised');
                    $fired = true;
                }
                // T+180: internal target passed → notify the customer (two choices).
                if ((int) $f->sla_stage < 3 && $now->gte($f->delivery_deadline_at)) {
                    $f->sla_stage = 3;
                    $f->sla_overdue = true;
                    $f->overdue_notice_at = $now;
                    $f->last_progress_notice_at = $now;
                    $f->save();
                    $this->notifications->overdueNotice($f);
                    $this->adminAlert('machine_sla_overdue', "Fulfilment #{$f->id} (user {$f->user_id}, region {$f->region_code}) passed the 3h internal delivery target; customer sent a progress notice with the two choices (contract deadline: 72h after payment)");
                    MachineFulfillmentLog::record($f->id, 'fulfillment.sla_overdue', '3h internal target passed; customer progress notice sent');
                    $fired = true;
                }
            }

            if ($f->isInFlight() && !$f->contract_overdue && $f->contract_deadline_at && $now->gte($f->contract_deadline_at)) {
                $f->contract_overdue = true;
                $f->contract_notice_at = $now;
                $f->save();
                $this->notifications->contractOverdueNotice($f);
                $this->adminAlert('machine_contract_overdue', "HIGH PRIORITY: Fulfilment #{$f->id} (user {$f->user_id}, region {$f->region_code}) has passed the 72h contractual delivery deadline after payment confirmation");
                MachineFulfillmentLog::record($f->id, 'fulfillment.contract_overdue', '72h contractual delivery deadline passed; customer notified');
                $fired = true;
            }

            if ($f->sla_overdue && $f->isInFlight()) {
                // Progress updates every 6h while overdue.
                $last = $f->last_progress_notice_at ?? $f->overdue_notice_at;
                if ($last && $now->gte($last->copy()->addHours(6))) {
                    $f->last_progress_notice_at = $now;
                    $f->save();
                    $this->notifications->progressUpdate($f);
                    MachineFulfillmentLog::record($f->id, 'fulfillment.progress_update', '6h progress notice sent');
                    $fired = true;
                }
                // Termination review: 24h after the notice without a choice,
                // or past the extended deadline after a "wait" choice. Admin
                // decides; nothing here refunds or re-purchases automatically.
                if (!$f->termination_review) {
                    $reviewAt = $f->user_choice === MachineFulfillment::CHOICE_WAIT_ORIGINAL && $f->extended_deadline_at
                        ? $f->extended_deadline_at
                        : $f->overdue_notice_at?->copy()->addHours(24);
                    if ($reviewAt && $now->gte($reviewAt)) {
                        $f->termination_review = true;
                        $f->save();
                        $this->adminAlert('machine_termination_review', "Fulfilment #{$f->id} (user {$f->user_id}, region {$f->region_code}) entered termination review: still undelivered after the extended window; no new purchase, no refund — admin to decide");
                        MachineFulfillmentLog::record($f->id, 'fulfillment.termination_review', 'entered termination review');
                        $fired = true;
                    }
                }
            }
            return $fired;
        });
    }

    // ------------------------------------------------------------ helpers

    private function resetInternalSlaClock(MachineFulfillment $f): void
    {
        $f->sla_overdue = false;
        $f->sla_stage = 0;
        $f->overdue_notice_at = null;
        $f->extended_deadline_at = null;
        $f->termination_review = false;
        $f->delivery_deadline_at = now()->addMinutes(self::DELIVERY_SLA_MINUTES);
    }

    private function transition(MachineFulfillment $f, string $to, string $event, ?string $detail = null, ?int $adminId = null): MachineFulfillment
    {
        $from = $f->status;
        $f->status = $to;
        $f->save();
        MachineFulfillmentLog::record($f->id, $event, $detail ?? "{$from} -> {$to}", $adminId ? MachineFulfillmentLog::ACTOR_ADMIN : MachineFulfillmentLog::ACTOR_SYSTEM, $adminId);
        return $f;
    }

    private function assertStatus(MachineFulfillment $f, array $allowed): void
    {
        if (!in_array($f->status, $allowed, true)) {
            throw new \InvalidArgumentException("fulfilment #{$f->id} is {$f->status}; expected one of " . implode(',', $allowed));
        }
    }

    private function adminAlert(string $type, string $message): void
    {
        // Merge composition: the hand-rolled message-keyed dedupe that
        // used to live here predates the alerts table's invariant --
        // one OPEN alert per (kit_id, purpose_id, alert_type), enforced
        // by the generated open_unique_key unique index. Machine alerts
        // carry null kit/purpose, so a second fulfilment's alert of the
        // same type collided with the first one's key and the insert
        // threw. EnterpriseInventoryAlert::raise() (F-P-12-29) is the
        // adjudicated API for exactly this invariant, race handling
        // included; delegate to it.
        EnterpriseInventoryAlert::raise(null, null, $type, $message);
    }
}
