<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InviteCode extends Model
{
    protected $table = 'v2_invite_code';
    protected $dateFormat = 'U';
    // F-P-13-08: without an explicit list the model inherits
    // Laravel's fully-guarded default and every create()/fill()
    // throws MassAssignmentException.
    protected $fillable = [
        'user_id',
        'code',
        'status',
        'pv',
    ];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'status' => 'boolean',
    ];

    const STATUS_UNUSED = 0;
    const STATUS_USED = 1;
}
