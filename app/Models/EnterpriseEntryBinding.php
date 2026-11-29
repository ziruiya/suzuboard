<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ENT-R2 frozen node-level entry binding: one row per kit node mapping
 * kit + role to the own-relay machine, the SB-RELAY rule, the dedicated
 * ingress port and the per-role DNS alias (+ Cloudflare record id).
 */
class EnterpriseEntryBinding extends Model
{
    protected $table = 'suzu_enterprise_entry_bindings';
    protected $guarded = ['id'];
    protected $casts = [
        'kit_id' => 'integer',
        'inventory_node_id' => 'integer',
        'inventory_rule_id' => 'integer',
        'server_id' => 'integer',
        'relay_machine_id' => 'integer',
        'relay_rule_id' => 'integer',
        'ingress_port' => 'integer',
    ];

    public const STATUS_PENDING = 'PENDING';
    public const STATUS_RULE_CREATED = 'RULE_CREATED';
    public const STATUS_APPLIED = 'APPLIED';
    public const STATUS_SYNCED = 'SYNCED';
    public const STATUS_SNAPSHOT_DONE = 'SNAPSHOT_DONE';
    public const STATUS_COMPLETE = 'COMPLETE';
    public const STATUS_FAILED = 'FAILED';

    public function kit(): BelongsTo
    {
        return $this->belongsTo(EnterpriseInventoryKit::class, 'kit_id');
    }

    public function relayRule(): BelongsTo
    {
        return $this->belongsTo(RelayRule::class, 'relay_rule_id');
    }

    public function relayMachine(): BelongsTo
    {
        return $this->belongsTo(ServerMachine::class, 'relay_machine_id');
    }
}
