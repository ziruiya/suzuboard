<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class DeviceStateService
{
    private const PREFIX = 'user_devices:';
    private const TTL = 300;                     // device state ttl
    private const DB_THROTTLE = 10;             // update db throttle

    /**
     * Only alive_complete: true authorizes replacement of the entire node's
     * snapshot. Legacy reports refresh the reported IPs until their normal TTL.
     */
    public function reportDevices(int $nodeId, array $report, bool $complete): void
    {
        $devices = [];
        foreach ($report as $userId => $ips) {
            if (!ctype_digit((string) $userId) || !is_array($ips)
                || count(array_filter($ips, 'is_string')) !== count($ips)) {
                // A malformed snapshot must never authorize deletions.
                $complete = false;
                continue;
            }
            // F-P-18-03: after port stripping, every entry must be a real
            // IP address; anything else is dropped (and voids completeness,
            // like any other malformed entry) instead of being stored and
            // later counted / served as a device IP.
            $valid = [];
            foreach ($ips as $ip) {
                $normalized = self::normalizeIP($ip);
                if (filter_var($normalized, FILTER_VALIDATE_IP) !== false) {
                    $valid[] = $normalized;
                } else {
                    $complete = false;
                }
            }
            $devices[(int) $userId] = array_values(array_unique($valid));
        }

        if (!$complete && !$devices) {
            return;
        }

        $prefix = config('database.redis.options.prefix', '') . self::PREFIX;
        // Serialize complete and legacy writes in Redis. Fields for other
        // nodes in the shared per-user hashes are preserved.
        $affected = Redis::eval(<<<'LUA'
            local prefix = ARGV[1]
            local node = ARGV[2] .. ':'
            local devices = cjson.decode(ARGV[3])
            local affected = {}
            if ARGV[4] == '1' then
                -- F-P-18-01: SCAN (cursor, batched) instead of the blocking
                -- KEYS over the whole keyspace. HDEL is idempotent, so a key
                -- revisited by SCAN is harmless. The deletion predicate is
                -- the field name's node prefix only: a complete report
                -- replaces this node's whole snapshot, so every field of
                -- this node is deleted and the write loop below re-adds
                -- the reported ones. Field values (timestamps) play no
                -- part here -- the freshness predicate used with HGETALL
                -- pairs in getNodeDevices must not be copied into this
                -- HKEYS loop (its fields/i/now/ttl do not exist in this
                -- script; R2-P3-062 did exactly that and every
                -- alive_complete report failed in Lua).
                local cursor = '0'
                repeat
                    local scan = redis.call('SCAN', cursor, 'MATCH', prefix .. '*', 'COUNT', 100)
                    cursor = scan[1]
                    for _, key in ipairs(scan[2]) do
                        for _, field in ipairs(redis.call('HKEYS', key)) do
                            if string.sub(field, 1, #node) == node then
                                redis.call('HDEL', key, field)
                                affected[string.sub(key, #prefix + 1)] = true
                            end
                        end
                    end
                until cursor == '0'
            end
            for uid, ips in pairs(devices) do
                local key = prefix .. uid
                for _, ip in ipairs(ips) do
                    redis.call('HSET', key, node .. ip, ARGV[5])
                end
                if #ips > 0 then
                    redis.call('EXPIRE', key, ARGV[6])
                end
                affected[uid] = true
            end
            local result = {}
            for uid, _ in pairs(affected) do
                table.insert(result, uid)
            end
            return result
            LUA, 0, $prefix, (string) $nodeId, json_encode((object) $devices, JSON_THROW_ON_ERROR),
            $complete ? '1' : '0', (string) time(), (string) self::TTL);

        if ($affected === false) {
            // A failed script must surface as itself: before this guard the
            // foreach below turned it into a secondary "foreach() argument
            // must be of type array|object, bool given" error that hid the
            // Lua failure (and its node) from the logs entirely.
            Log::error('device state report: redis script failed', [
                'node_id' => $nodeId,
                'complete' => $complete,
                'reported_users' => count($devices),
                'script' => 'reportDevices complete-cleanup+write',
            ]);
            throw new \RuntimeException("DeviceStateService reportDevices: redis script failed for node {$nodeId}");
        }

        foreach ($affected as $userId) {
            $this->notifyUpdate((int) $userId);
        }
    }

    /**
     * 获取某节点的所有设备数据
     * 返回: {userId: [ip1, ip2, ...], ...}
     */
    public function getNodeDevices(int $nodeId): array
    {
        // F-P-18-01: cursor SCAN inside Lua instead of the blocking
        // keys() over the whole keyspace. Returns a flat
        // [uid, ip, uid, ip, ...] list in the original field order.
        $prefix = config('database.redis.options.prefix', '') . self::PREFIX;
        $flat = Redis::eval(<<<'LUA'
            local prefix = ARGV[1]
            local node = ARGV[2]
            local now = tonumber(ARGV[3])
            local ttl = tonumber(ARGV[4])
            local cursor = '0'
            local result = {}
            repeat
                local scan = redis.call('SCAN', cursor, 'MATCH', prefix .. '*', 'COUNT', 100)
                cursor = scan[1]
                for _, key in ipairs(scan[2]) do
                    local fields = redis.call('HGETALL', key)
                    for i = 1, #fields, 2 do
                        local field = fields[i]
                        if string.sub(field, 1, #node) == node and tonumber(fields[i + 1]) ~= nil and now - tonumber(fields[i + 1]) <= ttl then
                            table.insert(result, string.sub(key, #prefix + 1))
                            table.insert(result, string.sub(field, #node + 1))
                        end
                    end
                end
            until cursor == '0'
            return result
            LUA, 0, $prefix, "{$nodeId}:", time(), self::TTL);

        $result = [];
        foreach (array_chunk((array) $flat, 2) as $pair) {
            if (count($pair) === 2) {
                $result[(int) $pair[0]][] = $pair[1];
            }
        }

        return $result;
    }

    /**
     * 删除某节点某用户的设备
     */
    public function removeNodeDevices(int $nodeId, int $userId): void
    {
        $key = self::PREFIX . $userId;
        $prefix = "{$nodeId}:";

        foreach (Redis::hkeys($key) as $field) {
            if (str_starts_with($field, $prefix)) {
                Redis::hdel($key, $field);
            }
        }
    }

    /**
     * 清除节点所有设备数据（用于节点断开连接）
     */
    public function clearAllNodeDevices(int $nodeId): array
    {
        $oldDevices = $this->getNodeDevices($nodeId);
        $prefix = "{$nodeId}:";

        foreach ($oldDevices as $userId => $ips) {
            $key = self::PREFIX . $userId;
            foreach (Redis::hkeys($key) as $field) {
                if (str_starts_with($field, $prefix)) {
                    Redis::hdel($key, $field);
                }
            }
            $this->notifyUpdate($userId);
        }

        return array_keys($oldDevices);
    }

    /**
     * get user device count (deduplicated by IP, filter expired data)
     */
    public function getDeviceCount(int $userId): int
    {
        $data = Redis::hgetall(self::PREFIX . $userId);
        $now = time();
        $ips = [];

        foreach ($data as $field => $timestamp) {
            if ($now - $timestamp <= self::TTL) {
                $ips[] = substr($field, strpos($field, ':') + 1);
            }
        }

        return count(array_unique($ips));
    }

    /**
     * get user device count (for alivelist interface)
     */
    public function getAliveList(Collection $users): array
    {
        if ($users->isEmpty()) {
            return [];
        }

        $result = [];
        foreach ($users as $user) {
            $count = $this->getDeviceCount($user->id);
            if ($count > 0) {
                $result[$user->id] = $count;
            }
        }

        return $result;
    }

    /**
     * get devices of multiple users (for sync.devices, filter expired data)
     */
    public function getUsersDevices(array $userIds): array
    {
        $result = [];
        $now = time();
        foreach ($userIds as $userId) {
            $data = Redis::hgetall(self::PREFIX . $userId);
            if (!empty($data)) {
                $ips = [];
                foreach ($data as $field => $timestamp) {
                    if ($now - $timestamp <= self::TTL) {
                        $ips[] = substr($field, strpos($field, ':') + 1);
                    }
                }
                if (!empty($ips)) {
                    $result[$userId] = array_values(array_unique($ips));
                }
            }
        }

        return $result;
    }

    /**
     * Strip port from IP address: "1.2.3.4:12345" → "1.2.3.4", "[::1]:443" → "::1"
     */
    private static function normalizeIP(string $ip): string
    {
        // [IPv6]:port
        if (preg_match('/^\[(.+)\]:\d+$/', $ip, $m)) {
            return $m[1];
        }
        // IPv4:port
        if (preg_match('/^(\d+\.\d+\.\d+\.\d+):\d+$/', $ip, $m)) {
            return $m[1];
        }
        return $ip;
    }

    /**
     * notify update (throttle control)
     */
    public function notifyUpdate(int $userId): void
    {
        // F-P-18-02: the DB_THROTTLE setnx gate was commented out, so every
        // device report wrote the users row unconditionally. The gate is
        // restored: within the throttle window only the last_online_at
        // refresh is skipped. A changed device count is still persisted
        // immediately, so online_count never goes stale behind the gate.
        $dbThrottleKey = "device:db_throttle:{$userId}";
        $count = $this->getDeviceCount($userId);

        if (Redis::setnx($dbThrottleKey, 1)) {
            Redis::expire($dbThrottleKey, self::DB_THROTTLE);
        } else {
            $current = User::query()->whereKey($userId)->value('online_count');
            if ($current !== null && (int) $current === $count) {
                return;
            }
        }

        User::query()
            ->whereKey($userId)
            ->update([
                'online_count' => $count,
                'last_online_at' => now(),
            ]);
    }
}
