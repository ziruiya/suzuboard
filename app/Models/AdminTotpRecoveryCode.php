<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminTotpRecoveryCode extends Model
{
    protected $dateFormat = 'U';
    // R2-P3-056 (F-P-12-25): same closure as AdminTotpCredential —
    // $hidden guards output only; mass assignment of code_hash / used_at
    // is closed at the model layer (TotpService creates rows from
    // server-built attribute sets via forceFill semantics).
    protected $fillable = [];
    protected $hidden = ['code_hash'];
}
