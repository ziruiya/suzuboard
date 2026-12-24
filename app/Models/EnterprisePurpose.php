<?php

namespace App\Models;

use App\Services\Enterprise\EnterpriseBlueprintEvaluator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * App\Models\EnterprisePurpose — one enterprise SKU (e.g. JP_TIKTOK).
 *
 * The row doubles as the build blueprint for kits of this SKU: machine,
 * wire protocol, entry provider and port bases are filled in by ops before
 * the kit builder can produce stock.
 */
class EnterprisePurpose extends Model
{
    protected $table = 'suzu_enterprise_purpose';
    protected $guarded = ['id'];
    protected $casts = [
        'is_active' => 'boolean',
        'machine_id' => 'integer',
        'landing_port_base' => 'integer',
        'entry_port_base' => 'integer',
    ];

    public const PROTOCOL_REALITY = 'vless_reality';
    public const PROTOCOL_SW1 = 'vless_tls_ws';

    public const PROVIDER_CSMZZMB = 'csmzzmb';
    public const PROVIDER_GOST = 'gost';
    public const PROVIDER_VX = 'vx';
    /** ENT-R2: entry provided by our own SB-RELAY machines (relay_rule_id set). */
    public const PROVIDER_RELAY = 'relay';

    public function kits(): HasMany
    {
        return $this->hasMany(EnterpriseInventoryKit::class, 'purpose_id');
    }

    public function config(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(EnterpriseInventoryConfig::class, 'purpose_id');
    }

    public function blueprintComplete(): bool
    {
        // R2-P3-056 (F-P-12-35): a malformed evaluator result is a
        // contract breach, not a business "incomplete" verdict — fail
        // loudly instead of silently converting it via an undefined-key
        // warning into a false business conclusion.
        $result = app(EnterpriseBlueprintEvaluator::class)->evaluate($this);
        if (!isset($result['structure']['verdict'])) {
            throw new \UnexpectedValueException(
                'EnterpriseBlueprintEvaluator result is missing [structure][verdict] (R2-P3-056 / F-P-12-35)'
            );
        }
        return $result['structure']['verdict'] === EnterpriseBlueprintEvaluator::COMPLETE;
    }

    /** Model A region code (JP/HK); falls back to parsing the SKU code. */
    public function regionCode(): ?string
    {
        if (!empty($this->region)) {
            return $this->region;
        }
        $parts = explode('_', (string) $this->code, 2);
        return $parts[0] ?? null;
    }

    /** Model A usage key (TIKTOK/SHOPPING/TRADE/GENERAL); falls back to parsing the SKU code. */
    public function usageKey(): ?string
    {
        if (!empty($this->usage_key)) {
            return $this->usage_key;
        }
        $parts = explode('_', (string) $this->code, 2);
        return $parts[1] ?? null;
    }
}
