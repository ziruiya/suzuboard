<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable per-kit snapshot of the client-facing contract (entry address,
 * port, protocol parameters) captured when a kit is built. Complements —
 * does not replace — the SB-Endpoint-01 contract registry.
 */
class EnterpriseKitContractSnapshot extends Model
{
    protected $table = 'suzu_enterprise_kit_contract_snapshots';
    protected $guarded = ['id'];
    /**
     * R2-P2-003 (F-D-02-53): the snapshot's uuid column used to store the
     * customer's live connection UUID in plaintext, so a leak of this
     * snapshot table was a leak of working connection credentials. The
     * snapshot never needs the credential itself — its only consumer
     * compares the value across contract versions for drift — so a
     * SHA-256 hash preserves every legitimate use while making the
     * stored value useless as a credential. Values that are already a
     * 64-char hash (or empty, the pre-assignment state) pass through
     * unchanged, so replicate/copy-forward paths stay stable.
     */
    public function setUuidAttribute(?string $value): void
    {
        if ($value === null || $value === '' || preg_match('/^[0-9a-f]{64}$/', $value) === 1) {
            $this->attributes['uuid'] = $value;

            return;
        }

        $this->attributes['uuid'] = hash('sha256', $value);
    }

    protected $casts = [
        'kit_id' => 'integer',
        'server_id' => 'integer',
        'contract_version' => 'integer',
        'entry_port' => 'integer',
        'target_port' => 'integer',
        'revision' => 'integer',
        'captured_at' => 'datetime',
    ];

    public function kit(): BelongsTo
    {
        return $this->belongsTo(EnterpriseInventoryKit::class, 'kit_id');
    }
}
