<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminTotpCredential extends Model
{
    protected $dateFormat = 'U';
    // R2-P3-056 (F-P-12-24): $hidden only guards serialisation output.
    // Mass assignment is closed as well — TotpService writes credentials
    // via updateOrCreate()/forceFill on server-built attribute sets, so
    // secret_encrypted/enabled/last_used_step can never be populated from
    // an unfiltered caller array.
    protected $fillable = [];
    protected $hidden = ['secret_encrypted'];
    protected $casts = ['enabled' => 'boolean', 'last_used_step' => 'integer'];
}
