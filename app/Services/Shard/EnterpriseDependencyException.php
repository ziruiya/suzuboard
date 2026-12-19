<?php

namespace App\Services\Shard;

use RuntimeException;

/**
 * Shard B4 (design §8.2): a dangerous machine/server operation was
 * refused because the object still carries enterprise dependencies.
 *
 * Carries the concrete dependency list so the admin API can return
 * it verbatim and the page can show the operator exactly what has
 * to be moved or disposed of first ("拒绝时列出具体企业依赖") —
 * a bare refusal without the list would leave the operator unable
 * to clear the block.
 */
final class EnterpriseDependencyException extends RuntimeException
{
    /**
     * @param list<array{type: string, id: int, label: string, detail: string}> $dependencies
     */
    public function __construct(
        public readonly array $dependencies,
        string $operation = 'operation',
    ) {
        parent::__construct("enterprise dependencies block this {$operation}: "
            . implode('; ', array_map(
                fn (array $d) => "{$d['type']}#{$d['id']} {$d['label']} ({$d['detail']})",
                $dependencies
            )));
    }
}
