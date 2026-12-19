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
        $failed = array_values(array_filter($checks, fn (array $c) => !$c['ok']));
        parent::__construct('shard disable preflight failed: '
            . implode('; ', array_map(
                fn (array $c) => "{$c['key']}={$c['count']} ({$c['label']})",
                $failed
            )));
    }
}
