<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    protected $table = 'v2_payment';
    protected $dateFormat = 'U';
    // D-P1-19 (same standard as Order): only the fields the admin
    // payment-method form controls are fillable. config (gateway
    // credentials), enable and uuid are written by the admin save
    // service via forceFill() or explicit property assignment.
    protected $fillable = [
        'name',
        'icon',
        'payment',
        'notify_domain',
        'handling_fee_fixed',
        'handling_fee_percent',
        'sort',
    ];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'config' => 'array',
        'enable' => 'boolean'
    ];

    protected $hidden = [
        'config',
    ];
}
