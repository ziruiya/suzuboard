<?php

// DB-06 (F-TP-25-16): this fake re-implements the production Lua
// scripts in PHP. Its observable semantics are pinned by
// Tests\Unit\Support\NodeRedisFakeContractTest; keep the two in step.

namespace Tests\Support;

class NodeRedisFake
{
    public array $values = [];
    /** @var array<string, int> key => unix expiry recorded by setex (F-TP-25-17) */
    public array $expiresAt = [];
    public array $hashes = [];
    public array $published = [];
    public int $subscribers = 1;
    public ?\Closure $beforePublish = null;

    public function get(string $key): string|false
    {
        // F-TP-25-17: honour the TTL recorded by setex — an expired key
        // reads as missing, exactly like a real Redis GET.
        if (isset($this->expiresAt[$key]) && $this->expiresAt[$key] <= time()) {
            unset($this->values[$key], $this->expiresAt[$key]);
            return false;
        }
        return $this->values[$key] ?? false;
    }

    public function setex(string $key, int $ttl, string $value): void
    {
        $this->values[$key] = $value;
        $this->expiresAt[$key] = time() + $ttl;
    }

    public function hget(string $key, string $field): string|false
    {
        return $this->hashes[$key][$field] ?? false;
    }

    public function hgetall(string $key): array
    {
        // F-TP-25-18: one consistent key rule for every method. Writers in
        // this fake store hashes both under the bare key and under the
        // config-prefixed key (the device Lua branch receives pre-prefixed
        // keys); accept the exact key first, then the prefixed form — the
        // same data must be reachable however it was written.
        if (isset($this->hashes[$key])) {
            return $this->hashes[$key];
        }
        return $this->hashes[config('database.redis.options.prefix', '') . $key] ?? [];
    }

    public function eval(string $script, int $keys, mixed ...$args): mixed
    {
        if ($keys === 3) {
            [$counter, $delivered, $pending, $node, $revision, $channel, $message] = $args;
            if ($message !== '' && $this->beforePublish) {
                $callback = $this->beforePublish;
                $this->beforePublish = null;
                $callback();
            }
            if (($this->values[$counter] ?? 0) > $revision) {
                return 0;
            }
            $this->values[$counter] = $revision;
            if ($this->hget($delivered, $node) !== $revision) {
                $this->hashes[$pending][$node] = $revision;
            }
            if ($message !== '' && $this->subscribers > 0) {
                $this->published[] = $message;
                return $this->subscribers;
            }
            return 0;
        }

        if ($keys === 2 && str_starts_with($args[0], 'node:state_delivered:')) {
            [$delivered, $pending, $node, $revision] = $args;
            if (($this->hashes[$delivered][$node] ?? 0) <= $revision) {
                $this->hashes[$delivered][$node] = $revision;
            }
            if (($this->hashes[$pending][$node] ?? 0) <= $revision) {
                unset($this->hashes[$pending][$node]);
            }
            return null;
        }

        if ($keys === 0 && str_contains($script, 'local devices = cjson.decode')) {
            [$prefix, $node, $json, $complete, $timestamp] = $args;
            $affected = [];
            if ($complete === '1') {
                foreach ($this->hashes as $key => &$fields) {
                    if (!str_starts_with($key, $prefix)) {
                        continue;
                    }
                    foreach (array_keys($fields) as $field) {
                        if (str_starts_with($field, $node . ':')) {
                            unset($fields[$field]);
                            $affected[] = substr($key, strlen($prefix));
                        }
                    }
                }
                unset($fields);
            }
            foreach (json_decode($json, true, flags: JSON_THROW_ON_ERROR) as $uid => $ips) {
                foreach ($ips as $ip) {
                    $this->hashes[$prefix . $uid]["{$node}:{$ip}"] = $timestamp;
                }
                $affected[] = (string) $uid;
            }

            return array_unique($affected);
        }

        if ($keys === 0 && str_contains($script, "redis.call('HGETALL'")) {
            [$prefix, $node] = $args;
            $result = [];
            foreach ($this->hashes as $key => $fields) {
                if (!str_starts_with($key, $prefix)) {
                    continue;
                }
                foreach ($fields as $field => $timestamp) {
                    if (str_starts_with($field, $node)) {
                        $result[] = substr($key, strlen($prefix));
                        $result[] = substr($field, strlen($node));
                    }
                }
            }
            return $result;
        }

        if ($keys === 2 && $args[0] === 'device:push_pending_nodes') {
            return null;
        }

        throw new \LogicException('Unexpected Redis script in node test');
    }

    public function setnx(string $key, mixed $value): int
    {
        if (array_key_exists($key, $this->values)) {
            return 0;
        }
        $this->values[$key] = (string) $value;
        return 1;
    }

    public function expire(string $key, int $ttl): bool
    {
        return true;
    }

    public function publish(string $channel, string $message): int
    {
        $this->published[] = $message;
        return $this->subscribers;
    }
}
