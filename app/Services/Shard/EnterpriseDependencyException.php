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
        // F-P-30-09: tolerate dependency rows with missing keys.
        // Interpolating $d['type'] / $d['id'] / ... unconditionally
        // raised undefined-key warnings and produced a mangled
        // message exactly when the caller handed in a partial row —
        // the exception's own construction failure then masked the
        // refusal reason it exists to communicate. Missing fields
        // render as explicit placeholders instead.
        parent::__construct("enterprise dependencies block this {$operation}: "
            . implode('; ', array_map(
                fn (array $d) => ($d['type'] ?? 'dependency') . '#' . ($d['id'] ?? '?')
                    . ' ' . ($d['label'] ?? '(unnamed)')
                    . ' (' . ($d['detail'] ?? 'no detail recorded') . ')',
                $dependencies
            )));
    }
}
