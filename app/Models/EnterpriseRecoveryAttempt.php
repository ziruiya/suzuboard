<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One verification round of a kit recovery episode (ENT-R1). Rounds are
 * append-only evidence: when a round ran, what the full verification
 * returned, and how it ended. The recovery service is the only writer.
 */
class EnterpriseRecoveryAttempt extends Model
{
    protected $table = 'suzu_enterprise_recovery_attempts';
    protected $guarded = ['id'];
    protected $casts = [
        'kit_id' => 'integer',
        'round_no' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public const OUTCOME_PENDING = 'PENDING';
    public const OUTCOME_PASS = 'PASS';
    public const OUTCOME_FAIL = 'FAIL';

    public function kit(): BelongsTo
    {
        return $this->belongsTo(EnterpriseInventoryKit::class, 'kit_id');
    }
}
