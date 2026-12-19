<?php

namespace App\Services\Log3;

/**
 * BrowseLog canonical row-set fingerprint (design v2 SS5.2).
 *
 * The lite row set of one (node, hour) is sorted by (user_id, dest, kind)
 * with a bytewise dest comparison, each row rendered as "u|d|k|f|l",
 * lines joined with "\n" (no trailing newline), sha256 hex of the result.
 * The agent exporter implements the identical rule in Go
 * (internal/log3/browseexport.go); a shared fixture pins both sides.
 */
final class BrowseHash
{
    /**
     * @param list<array{u:int,d:string,k:int,f:int,l:int}> $rows
     */
    public static function forRows(array $rows): string
    {
        $sorted = array_values($rows);
        usort($sorted, static function (array $a, array $b): int {
            if ($a['u'] !== $b['u']) {
                return $a['u'] <=> $b['u'];
            }
            $byDest = strcmp((string) $a['d'], (string) $b['d']);
            if ($byDest !== 0) {
                return $byDest;
            }

            return $a['k'] <=> $b['k'];
        });
        $lines = [];
        foreach ($sorted as $row) {
            $lines[] = $row['u'] . '|' . $row['d'] . '|' . $row['k'] . '|'
                . $row['f'] . '|' . $row['l'];
        }

        return hash('sha256', implode("\n", $lines));
    }
}
