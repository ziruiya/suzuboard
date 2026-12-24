<?php

namespace App\Services\Shard;

use RuntimeException;

/**
 * Shard B4 (design §10.3): a shard status transition to DISABLED
 * was refused because one or more of the full disable preconditions
 * is not met. Carries the complete preflight checklist so the admin
 * page can show every failing item at once instead of failing one
 * item per attempt.
 */
final class ShardLifecycleException extends RuntimeException
{
    /**
     * @param list<array{key: string, label: string, ok: bool, count: int|null, detail: string}> $checks
     */
    public function __construct(
        public readonly array $checks,
    ) {
        // F-P-31-06: validate the checklist shape and the premise
        // that at least one check actually failed; a malformed or
        // all-ok checklist must not produce a misleading message.
        foreach ($checks as $i => $c) {
            foreach (['key', 'label', 'ok', 'count'] as $k) {
                if (!is_array($c) || !array_key_exists($k, $c)) {
                    throw new \InvalidArgumentException("shard lifecycle check #{$i} is missing key '{$k}'");
                }
            }
        }
        $failed = array_values(array_filter($checks, fn (array $c) => !$c['ok']));
        if ($failed === []) {
            throw new \InvalidArgumentException('ShardLifecycleException requires at least one failed check');
        }
        parent::__construct('shard disable preflight failed: '
            . implode('; ', array_map(
                fn (array $c) => "{$c['key']}={$c['count']} ({$c['label']})",
                $failed
            )));
    }
}
