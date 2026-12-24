<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EnterpriseInventoryAlert extends Model
{
    protected $table = 'suzu_enterprise_inventory_alerts';
    protected $guarded = ['id'];
    protected $casts = [
        'purpose_id' => 'integer',
        'kit_id' => 'integer',
        'resolved_at' => 'datetime',
    ];

    public const STATUS_OPEN = 'OPEN';
    public const STATUS_ACKED = 'ACKED';
    public const STATUS_RESOLVED = 'RESOLVED';

    public const TYPE_RULE_STOCK_EMPTY = 'rule_stock_empty';
    public const TYPE_RULE_STOCK_LOW = 'rule_stock_low';
    public const TYPE_BLUEPRINT_INCOMPLETE = 'blueprint_incomplete';
    public const TYPE_WAITING_TOO_LONG = 'waiting_too_long';
    public const TYPE_HEALTH_QUARANTINED = 'health_quarantined';
    public const TYPE_DNS_ALIAS_PENDING = 'dns_alias_pending';
    public const TYPE_DELIVERY_VERIFY_FAILED = 'delivery_verify_failed';
    public const TYPE_KIT_VERIFY_FAILED = 'kit_verify_failed';
    public const TYPE_DELIVERY_VERIFY_DEFERRED = 'delivery_verify_deferred';
    public const TYPE_RULE_CAPACITY_WARN = 'rule_capacity_warn';
    public const TYPE_RULE_CAPACITY_STOP = 'rule_capacity_stop';
    public const TYPE_STOCK_LOW = 'stock_low';

    public static function raise(?int $purposeId, ?int $kitId, string $type, string $message): self
    {
        // One open alert per (kit, type) / (purpose, type) at a time.
        // F-P-12-29: the check and the insert now run inside one
        // transaction, and the database enforces the invariant through
        // the unique index on the generated open_unique_key column
        // (non-NULL only while a row is OPEN; see the
        // 2026_12_23_000001 migration). Two concurrent raisers can no
        // longer both pass the existence check: the loser's insert is
        // rejected by the unique index and it re-reads and returns the
        // winner's row instead of creating a duplicate OPEN alert.
        try {
            return \Illuminate\Support\Facades\DB::transaction(function () use ($purposeId, $kitId, $type, $message) {
                $existing = self::openAlert($purposeId, $kitId, $type);
                if ($existing) {
                    return $existing;
                }
                return self::create([
                    'purpose_id' => $purposeId,
                    'kit_id' => $kitId,
                    'alert_type' => $type,
                    'message' => $message,
                    'status' => self::STATUS_OPEN,
                ]);
            });
        } catch (\Illuminate\Database\QueryException) {
            $existing = self::openAlert($purposeId, $kitId, $type);
            if ($existing) {
                return $existing;
            }
            throw new \RuntimeException('EnterpriseInventoryAlert::raise could not create or find the open alert.');
        }
    }

    private static function openAlert(?int $purposeId, ?int $kitId, string $type): ?self
    {
        return self::where('alert_type', $type)
            ->where('status', self::STATUS_OPEN)
            ->when($kitId, fn($q) => $q->where('kit_id', $kitId), fn($q) => $q->whereNull('kit_id'))
            ->when($purposeId, fn($q) => $q->where('purpose_id', $purposeId), fn($q) => $q->whereNull('purpose_id'))
            ->first();
    }
}
