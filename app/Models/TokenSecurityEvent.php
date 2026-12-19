<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Audit row for subscription-token security events (subtoken-grace V1.0,
 * R-16/R-17). Plaintext tokens, subscribe URLs and protocol credentials
 * must never be written to this table.
 *
 * @property int $id
 * @property int $user_id
 * @property string $event_type reset_grace|reset_secure|reset_admin|reset_bulk|prev_revoked|prev_expired|prev_pull_anomaly
 * @property string $actor_type user|admin|ops|system
 * @property int|null $actor_id
 * @property string|null $mode grace|secure
 * @property int|null $prev_expires_at
 * @property string|null $reason
 * @property string $result
 * @property string|null $request_id
 * @property int $created_at
 */
class TokenSecurityEvent extends Model
{
    protected $table = 'suzu_token_security_events';
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = [
        'prev_expires_at' => 'integer',
        'created_at' => 'integer',
    ];
}
