<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommissionLog extends Model
{
    protected $table = 'v2_commission_log';
    protected $dateFormat = 'U';
    // R2-P3-056 (F-P-12-26): align with BalanceLog's append-only posture —
    // mass assignment is closed (CheckCommission writes via forceFill on
    // a server-built row) and model-level updates/deletes are rejected,
    // so a money ledger row cannot be rewritten through the model.
    protected $fillable = [];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp'
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new \RuntimeException('CommissionLog rows are immutable (R2-P3-056 / F-P-12-26)');
        });
        static::deleting(function () {
            throw new \RuntimeException('CommissionLog rows cannot be deleted via the model (R2-P3-056 / F-P-12-26)');
        });
    }
}
