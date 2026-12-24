<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $description
 * @property string $version
 * @property string $author
 * @property string $url
 * @property string $email
 * @property string $license
 * @property string $requires
 * @property string $config
 * @property string $type
 * @property boolean $is_enabled    
 */
class Plugin extends Model
{
    protected $table = 'v2_plugins';
    // F-P-13-29 checked and rejected: v2_plugins was created with
    // standard datetime timestamps() columns (migration
    // 2025_01_18_140511), NOT integer unix columns, so the default
    // date format is correct and 'U' would corrupt reads/writes.

    const TYPE_FEATURE = 'feature';
    const TYPE_PAYMENT = 'payment';

    // 默认不可删除的插件列表
    const PROTECTED_PLUGINS = [
        'epay',           // EPay
        'alipay_f2f',     // Alipay F2F
        'btcpay',         // BTCPay
        'coinbase',       // Coinbase
        'coin_payments',  // CoinPayments
        'mgate',          // MGate
        'telegram',       // Telegram
    ];

    // D-P1-19 (same standard as Order): only descriptive metadata is
    // fillable. code, type, config (gateway parameters) and is_enabled
    // are written by the plugin service layer (PluginManager /
    // PluginConfigService) via forceFill()/forceCreate() or query
    // builder updates, never by mass assignment.
    protected $fillable = [
        'name',
        'version',
        'installed_at',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
    ];

    public function scopeByType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }

    public function isFeaturePlugin(): bool
    {
        return $this->type === self::TYPE_FEATURE;
    }

    public function isPaymentPlugin(): bool
    {
        return $this->type === self::TYPE_PAYMENT;
    }

    public function isProtected(): bool
    {
        return in_array($this->code, self::PROTECTED_PLUGINS);
    }

    public function canBeDeleted(): bool
    {
        return !$this->isProtected();
    }

}
