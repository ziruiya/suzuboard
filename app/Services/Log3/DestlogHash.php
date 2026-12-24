<?php

namespace App\Services\Log3;

final class DestlogHash
{
    public static function forRows(array $rows): string
    {
        $encodedRows = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('DestlogHash rows must be arrays.');
            }
            $missingFields = [];
            foreach (['window_start_utc', 'node_id', 'user_id', 'agent_generation', 'dest_domain', 'dest_ip',
                'dest_port', 'fact_source', 'sessions', 'established', 'dial_fail', 'bytes_up', 'bytes_down',
                'evidence_quality', 'overflow', 'omitted_count', 'category'] as $field) {
                if (!array_key_exists($field, $row)) {
                    $missingFields[] = $field;
                }
            }
            $canonical = [
                'window_start_utc' => (string) ($row['window_start_utc'] ?? ''),
                'node_id' => (int) ($row['node_id'] ?? 0),
                'user_id' => (int) ($row['user_id'] ?? 0),
                'agent_generation' => (int) ($row['agent_generation'] ?? 0),
            ];
            if (array_key_exists('entry_mapping_id', $row) && (int) $row['entry_mapping_id'] !== 0) {
                $canonical['entry_mapping_id'] = (int) $row['entry_mapping_id'];
            }
            if (array_key_exists('entry_mapping_version', $row)
                && (string) $row['entry_mapping_version'] !== ''
                && (string) $row['entry_mapping_version'] !== '0') {
                $version = $row['entry_mapping_version'];
                if (is_numeric($version)) {
                    $version = (int) $version;
                }
                if ($version !== 0) {
                    $canonical['entry_mapping_version'] = $version;
                }
            }
            $canonical += [
                'dest_domain' => (string) ($row['dest_domain'] ?? ''),
                'dest_ip' => (string) ($row['dest_ip'] ?? ''),
                'dest_port' => (int) ($row['dest_port'] ?? 0),
                'fact_source' => (string) ($row['fact_source'] ?? ''),
                'sessions' => (int) ($row['sessions'] ?? 0),
                'established' => (int) ($row['established'] ?? 0),
                'dial_fail' => (int) ($row['dial_fail'] ?? 0),
                'bytes_up' => (int) ($row['bytes_up'] ?? 0),
                'bytes_down' => (int) ($row['bytes_down'] ?? 0),
                'evidence_quality' => (int) ($row['evidence_quality'] ?? 0),
                'overflow' => (bool) ($row['overflow'] ?? false),
                'omitted_count' => (int) ($row['omitted_count'] ?? 0),
                'category' => (string) ($row['category'] ?? ''),
            ];
            if ($missingFields !== []) {
                // Missing fields stay visible in the fingerprint instead of
                // being silently defaulted to the explicit 0/'' encoding.
                $canonical['missing_fields'] = $missingFields;
            }
            $json = json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
            $json = str_replace(
                ["\u{2028}", "\u{2029}", '<', '>', '&'],
                ['\\u2028', '\\u2029', '\\u003c', '\\u003e', '\\u0026'],
                $json,
            );
            $encodedRows[] = $json;
        }
        sort($encodedRows, SORT_STRING);

        return hash('sha256', '[' . implode(',', $encodedRows) . ']');
    }
}
