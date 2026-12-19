<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only ledger for spendable user balance (`v2_user.balance`).
 *
 * Pre-launch history cannot be reconstructed; ledger continuity begins at each
 * existing user's `opening_snapshot` row created during the table migration.
 * Commission balance (`v2_user.commission_balance`) belongs to CommissionLog.
 *
 * @property int $id
 * @property int $user_id
 * @property int $delta
 * @property int $balance_after
 * @property string $source_type
 * @property string|null $source_ref
 * @property string|null $idempotency_key
 * @property int $created_at
 */
class BalanceLog extends Model
{
    public const SOURCE_OPENING_SNAPSHOT = 'opening_snapshot';
    public const SOURCE_UNREGISTERED_CALLER = 'unregistered_caller';

    protected $table = 'suzu_balance_logs';
    protected $dateFormat = 'U';
    public const CREATED_AT = 'created_at';
    public const UPDATED_AT = null;

    protected $fillable = [];

    protected $casts = [
        'user_id' => 'integer',
        'delta' => 'integer',
        'balance_after' => 'integer',
        'created_at' => 'timestamp',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
