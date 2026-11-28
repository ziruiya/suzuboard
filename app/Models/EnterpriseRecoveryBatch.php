<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Audit record of a one-time frozen-whitelist registration batch
 * (ENT-R1). The unique batch_id makes re-runs idempotent: a repeated
 * batch returns its stored results instead of touching kits again.
 */
class EnterpriseRecoveryBatch extends Model
{
    protected $table = 'suzu_enterprise_recovery_batches';
    protected $guarded = ['id'];
    protected $casts = [
        'admin_id' => 'integer',
        'kit_ids' => 'array',
        'results' => 'array',
    ];
}
