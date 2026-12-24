<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * App\Models\EnterpriseInventoryKit — one pre-built set of dedicated lines:
 * one stock server group + two nodes (primary/backup) on one landing machine.
 */
class EnterpriseInventoryKit extends Model
{
    protected $table = 'suzu_enterprise_inventory_kits';
    protected $guarded = ['id'];
    protected $casts = [
        'purpose_id' => 'integer',
        'stock_group_id' => 'integer',
        'sequence' => 'integer',
        'current_user_id' => 'integer',
        'current_order_id' => 'integer',
        'current_contract_version' => 'integer',
        'health_fail_count' => 'integer',
        'held_order_id' => 'integer',
        'last_probe_at' => 'datetime',
        'last_probe_ok_at' => 'datetime',
        'last_full_probe_at' => 'datetime',
        'verify_expires_at' => 'datetime',
        'hold_expires_at' => 'datetime',
        'assigned_at' => 'datetime',
        'grace_until' => 'datetime',
        'recovery_cooldown_until' => 'datetime',
    ];

    /**
     * ENT-R1 quarantine sources. The assessed source lives in
     * quarantine_source; the first recorded source is preserved in
     * quarantine_original_source and never overwritten by re-assessment.
     */
    public const SOURCE_HEALTH_FAILURE = 'HEALTH_FAILURE';
    public const SOURCE_MANUAL = 'MANUAL';
    public const SOURCE_SECURITY = 'SECURITY';
    public const SOURCE_UNKNOWN = 'UNKNOWN';

    public const QUARANTINE_SOURCES = [
        self::SOURCE_HEALTH_FAILURE,
        self::SOURCE_MANUAL,
        self::SOURCE_SECURITY,
        self::SOURCE_UNKNOWN,
    ];

    /**
     * Status writes are funneled through EnterpriseInventoryService
     * (transition / transitionInLock), which lifts this guard around its
     * own save. Any other code path that tries to persist a changed
     * status is rejected by the updating hook below.
     */
    public static bool $statusGuardBypassed = false;

    /**
     * R2-P3-056 (F-P-12-30): kits whose status change is authorised for
     * the currently executing withoutStatusGuard() callback, keyed by
     * object id. The previous process-wide boolean let ANY kit changed
     * inside the callback window pass the guard — including kits a
     * nested service happened to touch. The bypass is now scoped to the
     * kits the transition layer explicitly registers for its own save.
     *
     * @var array<int, true>
     */
    public static array $statusGuardBypassedKitIds = [];

    public static function withoutStatusGuard(callable $fn): mixed
    {
        $previous = self::$statusGuardBypassed;
        self::$statusGuardBypassed = true;
        try {
            return $fn();
        } finally {
            self::$statusGuardBypassed = $previous;
        }
    }

    /**
     * Register one kit instance as bypass-authorised (used by
     * EnterpriseInventoryService around its own status saves).
     */
    public static function bypassStatusGuardFor(self $kit): void
    {
        self::$statusGuardBypassedKitIds[spl_object_id($kit)] = true;
    }

    public static function clearStatusGuardBypassFor(self $kit): void
    {
        unset(self::$statusGuardBypassedKitIds[spl_object_id($kit)]);
    }

    protected static function booted(): void
    {
        static::updating(function (self $kit) {
            if (!$kit->isDirty('status')) {
                return;
            }
            // Legacy unscoped bypass (no kit registered): kept working
            // for callers that wrap a save of a kit they hold but do not
            // register; registered scope takes precedence when present.
            $authorised = isset(self::$statusGuardBypassedKitIds[spl_object_id($kit)])
                || (self::$statusGuardBypassed && self::$statusGuardBypassedKitIds === []);
            if (!$authorised) {
                throw new \RuntimeException(
                    'Enterprise kit status may only change through EnterpriseInventoryService transitions (ENT-R1 guard)'
                );
            }
        });
        // NOTE (R2-P3-056 / F-P-12-30): creation is deliberately NOT
        // hooked — EnterpriseAssignmentService legitimately creates kits
        // directly in ASSIGNED_LEGACY for legacy assignments, so a
        // BUILDING-only creation rule would break a live path. The
        // residual surface (create-in-arbitrary-status and query-builder
        // updates, which fire no model events) is recorded in the batch
        // build note for the chief reviewer rather than papered over.
    }

    public function hasOpenRecoveryEpisode(): bool
    {
        return $this->recovery_episode_id !== null && $this->recovery_episode_id !== '';
    }

    public const STATUS_BUILDING = 'BUILDING';
    public const STATUS_VERIFYING = 'VERIFYING';
    public const STATUS_READY = 'READY';
    public const STATUS_HELD = 'HELD';
    public const STATUS_RESERVED = 'RESERVED';
    public const STATUS_ASSIGNED = 'ASSIGNED';
    public const STATUS_ASSIGNED_LEGACY = 'ASSIGNED_LEGACY';
    public const STATUS_GRACE_HELD = 'GRACE_HELD';
    public const STATUS_QUARANTINED = 'QUARANTINED';
    public const STATUS_RETIRED = 'RETIRED';

    /** Allowed forward transitions of the kit state machine. */
    public const TRANSITIONS = [
        self::STATUS_BUILDING => [self::STATUS_VERIFYING, self::STATUS_QUARANTINED, self::STATUS_RETIRED],
        self::STATUS_VERIFYING => [self::STATUS_READY, self::STATUS_BUILDING, self::STATUS_QUARANTINED],
        self::STATUS_READY => [self::STATUS_HELD, self::STATUS_QUARANTINED, self::STATUS_RETIRED],
        self::STATUS_HELD => [self::STATUS_RESERVED, self::STATUS_READY, self::STATUS_QUARANTINED],
        self::STATUS_RESERVED => [self::STATUS_ASSIGNED, self::STATUS_READY, self::STATUS_QUARANTINED],
        self::STATUS_ASSIGNED => [self::STATUS_GRACE_HELD, self::STATUS_QUARANTINED, self::STATUS_ASSIGNED_LEGACY],
        self::STATUS_ASSIGNED_LEGACY => [self::STATUS_ASSIGNED, self::STATUS_GRACE_HELD, self::STATUS_QUARANTINED],
        self::STATUS_GRACE_HELD => [self::STATUS_ASSIGNED, self::STATUS_QUARANTINED],
        self::STATUS_QUARANTINED => [self::STATUS_BUILDING, self::STATUS_RETIRED],
        self::STATUS_RETIRED => [],
    ];

    public function purpose(): BelongsTo
    {
        return $this->belongsTo(EnterprisePurpose::class, 'purpose_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(\App\Models\ServerGroup::class, 'stock_group_id');
    }

    public function nodes(): HasMany
    {
        return $this->hasMany(EnterpriseInventoryNode::class, 'kit_id');
    }

    public function rules(): HasMany
    {
        return $this->hasMany(EnterpriseInventoryRule::class, 'kit_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(EnterpriseInventoryLog::class, 'kit_id');
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /**
     * Assignment freshness gates from the design: a kit may only be handed
     * out when a full verification passed within the last 24h and a light
     * check passed within the last 6h.
     *
     * SB-ER-007: the light-check leg reads last_probe_ok_at — the last
     * PASSING probe — never last_probe_at (the last attempt). A kit
     * whose probes keep failing must age out of eligibility instead of
     * looking freshly checked forever.
     */
    public function freshnessOk(): bool
    {
        if (!$this->verify_expires_at || $this->verify_expires_at->isPast()) {
            return false;
        }
        if (!$this->last_probe_ok_at || $this->last_probe_ok_at->lt(now()->subHours(6))) {
            return false;
        }
        return true;
    }

    public function assignmentFresh(): bool
    {
        if ($this->status !== self::STATUS_READY) {
            return false;
        }
        return $this->freshnessOk();
    }
}
