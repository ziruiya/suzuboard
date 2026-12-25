<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * F-G-01-45 (wave7-t2a2-009): a pending Telegram binding confirmation.
 *
 * The bot-side /bind command only CREATES one of these records; the
 * binding itself takes effect exclusively when the account owner approves
 * it from an authenticated on-site session (TelegramController). A leaked
 * subscribe token alone can therefore no longer complete a binding.
 * Records expire 10 minutes after creation and are then inert.
 */
class TelegramBindRequest extends Model
{
    protected $table = 'telegram_bind_requests';
    protected $guarded = ['id'];
    protected $casts = [
        'expires_at' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_SUPERSEDED = 'superseded';

    /** Confirmation window fixed by the verdict: 10 minutes. */
    public const TTL_SECONDS = 600;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isLive(): bool
    {
        return $this->status === self::STATUS_PENDING && (int) $this->expires_at >= time();
    }

    /** Lazily fold an overdue pending record into the expired state. */
    public function expireIfOverdue(): bool
    {
        if ($this->status === self::STATUS_PENDING && (int) $this->expires_at < time()) {
            $this->forceFill(['status' => self::STATUS_EXPIRED])->save();
            return true;
        }
        return false;
    }
}
