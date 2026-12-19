<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminTotpCredential extends Model
{
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $hidden = ['secret_encrypted'];
    protected $casts = ['enabled' => 'boolean', 'last_used_step' => 'integer'];
}
