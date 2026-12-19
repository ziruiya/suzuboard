<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminTotpRecoveryCode extends Model
{
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $hidden = ['code_hash'];
}
