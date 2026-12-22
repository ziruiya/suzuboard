<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only audit record for everything that happens to an endpoint
 * contract: snapshots, supersessions, preflights, DNS cutovers, rollbacks.
 */
class SuzuEndpointChange extends Model
{
    protected $table = 'suzu_endpoint_changes';

    protected $guarded = ['id'];

    /**
     * F-P-14-16: append-only enforcement, mirroring the
     * SuzuEndpointContract guard. A change row is written once; the
     * only permitted later writes are the completion fields the
     * cutover/rollback services fill in on the row they just created
     * (new_binding, postcheck_result) and the rollback_status
     * transition out of 'none' (to 'failed' or 'rolled_back').
     * Every other field is a frozen audit fact, and rows can never
     * be deleted.
     */
    protected static function booted(): void
    {
        static::updating(function (SuzuEndpointChange $change) {
            $dirty = array_keys($change->getDirty());
            $allowed = ['new_binding', 'postcheck_result', 'rollback_status', 'updated_at'];
            $illegal = array_diff($dirty, $allowed);
            if (!empty($illegal)) {
                throw new LogicException(
                    'Endpoint changes are append-only; cannot modify: ' . implode(', ', $illegal)
                    . '. Record a new change row instead.'
                );
            }
            foreach (['new_binding', 'postcheck_result'] as $writeOnce) {
                if (in_array($writeOnce, $dirty, true) && !empty($change->getOriginal($writeOnce))) {
                    throw new LogicException(
                        'Endpoint changes are append-only; ' . $writeOnce . ' is already filled in and cannot be rewritten.'
                    );
                }
            }
            if (in_array('rollback_status', $dirty, true)) {
                if ($change->getOriginal('rollback_status') !== self::ROLLBACK_NONE) {
                    throw new LogicException('Endpoint change rollback_status can only transition out of none.');
                }
                if (!in_array($change->rollback_status, [self::ROLLBACK_FAILED, self::ROLLBACK_DONE], true)) {
                    throw new LogicException('Endpoint change rollback_status can only transition to failed or rolled_back.');
                }
            }
        });

        static::deleting(function () {
            throw new LogicException('Endpoint changes are append-only and cannot be deleted.');
        });
    }

    protected $casts = [
        'contract_id' => 'integer',
        'actor_id' => 'integer',
        'from_revision' => 'integer',
        'to_revision' => 'integer',
        'related_change_id' => 'integer',
        'old_binding' => 'array',
        'new_binding' => 'array',
        'precheck_result' => 'array',
        'postcheck_result' => 'array',
    ];

    public const ACTION_SNAPSHOT = 'snapshot';
    public const ACTION_SUPERSEDE = 'supersede';
    public const ACTION_PREFLIGHT = 'preflight';
    public const ACTION_DNS_CUTOVER = 'dns_cutover';
    public const ACTION_DNS_ROLLBACK = 'dns_rollback';

    public const ROLLBACK_NONE = 'none';
    public const ROLLBACK_DONE = 'rolled_back';
    public const ROLLBACK_FAILED = 'failed';

    public function contract(): BelongsTo
    {
        return $this->belongsTo(SuzuEndpointContract::class, 'contract_id');
    }
}
