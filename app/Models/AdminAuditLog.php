<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminAuditLog extends Model
{
    protected $table = 'v2_admin_audit_log';
    protected $dateFormat = 'U';
    // R2-P3-056 (F-P-12-23): audit rows are append-only evidence. Mass
    // assignment is closed (callers write via insert()/forceFill on
    // server-built rows), updates are rejected and deletes are rejected
    // at the model layer; the retention purge in ResetLog deletes through
    // the query builder, which does not fire model events.
    protected $fillable = [];
    public const UPDATED_AT = null;
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new \RuntimeException('AdminAuditLog rows are immutable (R2-P3-056 / F-P-12-23)');
        });
        static::deleting(function () {
            throw new \RuntimeException('AdminAuditLog rows cannot be deleted via the model (R2-P3-056 / F-P-12-23)');
        });
    }

    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
