<?php

namespace App\Services\Log3;

/**
 * BrowseLog canonical row-set fingerprint (design v2 SS5.2).
 *
 * The lite row set of one (node, hour) is sorted by (user_id, dest, kind,
 * first_off, last_off) with a bytewise dest comparison, each row rendered
 * as "u|d|k|f|l", lines joined with "\n" (no trailing newline), sha256 hex
 * of the result. Inside d, the characters \\, |, LF and CR are backslash-
 * escaped before rendering, so distinct row sets cannot render to the same
 * string; dests without those characters (every dest the panel admits)
 * render byte-identically to the historical rule. The agent exporter
 * implements the identical rule in Go (internal/log3/browseexport.go);
 * a shared fixture pins both sides.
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

            if ($a['k'] !== $b['k']) {
                return $a['k'] <=> $b['k'];
            }
            if ($a['f'] !== $b['f']) {
                return $a['f'] <=> $b['f'];
            }

            return $a['l'] <=> $b['l'];
        });
        $lines = [];
        foreach ($sorted as $row) {
            $dest = strtr((string) $row['d'], ['\\' => '\\\\', '|' => '\\|', "\n" => '\\n', "\r" => '\\r']);
            $lines[] = $row['u'] . '|' . $dest . '|' . $row['k'] . '|'
                . $row['f'] . '|' . $row['l'];
        }

        return hash('sha256', implode("\n", $lines));
    }
}
