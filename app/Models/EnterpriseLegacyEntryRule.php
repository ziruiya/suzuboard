<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ENT-R2: verbatim copy of a third-party entry rule (csmzzmb) stamped
 * VOID in the ledger before the live inventory rule is re-pointed at
 * the own-relay facts. The original content is preserved; nothing is
 * deleted at the third party.
 */
class EnterpriseLegacyEntryRule extends Model
{
    protected $table = 'suzu_enterprise_legacy_entry_rules';
    protected $guarded = ['id'];
    protected $casts = [
        'inventory_rule_id' => 'integer',
        'kit_id' => 'integer',
        'purpose_id' => 'integer',
        'public_entry_port' => 'integer',
        'target_port' => 'integer',
        'voided_at' => 'datetime',
        'row_snapshot' => 'array',
    ];

    public const STATUS_VOID = 'VOID';
}
