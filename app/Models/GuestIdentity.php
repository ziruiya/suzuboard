<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Marks a v2_user row as a guest-support identity (shadow account
 * created by the floating widget's guest channel). The row's presence
 * is the single source of truth for "this account is a guest"; the
 * account converts to a regular account by deleting the row.
 *
 * @property int $id
 * @property int $user_id
 * @property string $email normalized contact email at creation time
 * @property int $created_at
 * @property int $updated_at
 */
class GuestIdentity extends Model
{
    protected $table = 'v2_guest_identity';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp'
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public static function isGuest(int $userId): bool
    {
        return static::where('user_id', $userId)->exists();
    }

    public static function forUser(int $userId): ?static
    {
        return static::where('user_id', $userId)->first();
    }
}
