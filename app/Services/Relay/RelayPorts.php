<?php

namespace App\Services\Relay;

/**
 * SB-RELAY-01 port pool. Defaults fixed by the 2026-11-25 preflight
 * inventory: 20000–28999 measured with zero listeners on every
 * reachable machine; 29000–29999 is reserved headroom and stays
 * closed. F-P-29-08: the pool bounds are a deployment property, not a
 * source fingerprint — they can be moved via config/relay.php
 * (RELAY_PORT_POOL_MIN / RELAY_PORT_POOL_MAX) without a code change;
 * the constants remain the preflight defaults when no config is set.
 */
final class RelayPorts
{
    public const POOL_MIN = 20000;
    public const POOL_MAX = 28999;

    public static function poolMin(): int
    {
        $v = function_exists('config') ? config('relay.port_pool_min') : null;
        return is_numeric($v) ? (int) $v : self::POOL_MIN;
    }

    public static function poolMax(): int
    {
        $v = function_exists('config') ? config('relay.port_pool_max') : null;
        return is_numeric($v) ? (int) $v : self::POOL_MAX;
    }

    public static function inPool(int $port): bool
    {
        return $port >= self::poolMin() && $port <= self::poolMax();
    }
}
