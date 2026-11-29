<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ENT-R2 E-02 executor ledger row: one row per (batch, phase, subject)
 * carrying the old value, the new value, the result and the recovery
 * action, so every migration phase is re-entrant and auditable.
 */
class EnterpriseMigrationStep extends Model
{
    protected $table = 'suzu_enterprise_migration_steps';
    protected $guarded = ['id'];

    public const RESULT_OK = 'ok';
    public const RESULT_FAILED = 'failed';
    public const RESULT_SKIPPED = 'skipped';
    /** Persisted BEFORE an external write (DNS) so a crash cannot lose the intent (M-06). */
    public const RESULT_INTENT = 'intent';
}
