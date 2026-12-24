<?php

namespace App\Services\Log2;

use App\Services\Log1\Retention;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use stdClass;

final class ForensicReport
{
    private const MAX_INTEGER = 9007199254740991;

    public static function parse(stdClass $body, CarbonImmutable $received): array
    {
        $report = self::fields($body, [
            'type', 'machine_id', 'token', 'node_id', 'agent_generation', 'window_start_utc',
            'window_end_utc', 'shard_index', 'shard_total', 'dropped_total', 'observed_connections',
            'sketch_overflow_users', 'forensic_rows',
        ], ['clock_offset_ms', 'clock_sync_state', 'carried_domain_unattributed_sessions', 'sketch_overflow_saturated',
            'dropped_counter_base_unverified']);
        $report['clock_offset_ms'] ??= null;
        $report['clock_sync_state'] ??= null;
        if (!array_key_exists('carried_domain_unattributed_sessions', $report)) {
            $report['carried_domain_unattributed_sessions'] = 0;
        }
        if (!array_key_exists('sketch_overflow_saturated', $report)) {
            $report['sketch_overflow_saturated'] = false;
        }
        if ($report['type'] !== Schema::TYPE) {
            self::invalid('Unsupported forensic diagnostic type.');
        }
        foreach (['machine_id', 'node_id', 'agent_generation'] as $field) {
            self::integer($report[$field], $field, $field === 'agent_generation' ? 0 : 1, 2147483647);
        }
        if (!is_string($report['token']) || $report['token'] === '' || strlen($report['token']) > 255) {
            self::invalid('Invalid machine credentials.');
        }
        self::integer($report['dropped_total'], 'dropped_total', 0, self::MAX_INTEGER);
        self::integer($report['observed_connections'], 'observed_connections', 0, self::MAX_INTEGER);
        self::integer(
            $report['carried_domain_unattributed_sessions'],
            'carried_domain_unattributed_sessions',
            0,
            self::MAX_INTEGER,
        );
        self::integer($report['sketch_overflow_users'], 'sketch_overflow_users', 0, 2147483647);
        if (!is_bool($report['sketch_overflow_saturated'])) {
            self::invalid('Invalid sketch_overflow_saturated.');
        }
        if (array_key_exists('dropped_counter_base_unverified', $report)
            && !is_bool($report['dropped_counter_base_unverified'])) {
            self::invalid('Invalid dropped_counter_base_unverified.');
        }
        self::integer($report['shard_total'], 'shard_total', 1, 2147483647);
        self::integer($report['shard_index'], 'shard_index', 1, $report['shard_total']);

        $start = self::time($report['window_start_utc']);
        $end = self::time($report['window_end_utc']);
        if ($start->minute % 5 || $start->second !== 0 || !$end->eq($start->addMinutes(5))
            || $start->lt(Retention::cutoff($received, 3)) || $end->gt($received->addMinutes(5))) {
            self::invalid('Invalid or expired five-minute forensic window.');
        }
        $report['window_start_utc'] = $start->toDateTimeString();
        $report['window_end_utc'] = $end->toDateTimeString();
        if ($report['clock_offset_ms'] !== null) {
            self::integer($report['clock_offset_ms'], 'clock_offset_ms', -2147483648, 2147483647);
        }
        if ($report['clock_sync_state'] !== null) {
            self::choice($report['clock_sync_state'], 'clock_sync_state', Schema::CLOCK_SYNC_STATES);
        }
        if (($report['clock_offset_ms'] === null) !== ($report['clock_sync_state'] === null)) {
            self::invalid('Clock fields must both be absent or both be present.');
        }

        if (!is_array($report['forensic_rows']) || count($report['forensic_rows']) > 1024) {
            self::invalid('Invalid forensic_rows list.');
        }
        $rows = [];
        foreach ($report['forensic_rows'] as $row) {
            $row = self::fields($row, ['user_id', ...Schema::HISTOGRAM, ...Schema::TAXONOMY],
                ['domain_target_sessions', ...Schema::ESTIMATES, ...Schema::SHARES]);
            if (!array_key_exists('domain_target_sessions', $row)) {
                $row['domain_target_sessions'] = 0;
            }
            foreach ([...Schema::ESTIMATES, ...Schema::SHARES] as $field) {
                $row[$field] ??= null;
            }
            self::integer($row['user_id'], 'user_id', 1, self::MAX_INTEGER);
            self::integer($row['domain_target_sessions'], 'domain_target_sessions', 0, self::MAX_INTEGER);
            foreach (Schema::ESTIMATES as $field) {
                self::nullableNumber($row[$field], $field, 0, self::MAX_INTEGER);
                if ($row[$field] !== null && !is_int($row[$field])) {
                    // Integers keep their exact integer form; only genuinely
                    // fractional estimates are normalised to float.
                    $row[$field] = (float) $row[$field];
                }
            }
            foreach (Schema::SHARES as $field) {
                self::nullableNumber($row[$field], $field, 0, 1);
                if ($row[$field] !== null) {
                    $row[$field] = number_format((float) $row[$field], 4, '.', '');
                }
            }
            foreach ([...Schema::HISTOGRAM, ...Schema::TAXONOMY] as $field) {
                self::integer($row[$field], $field, 0, self::MAX_INTEGER);
            }
            if (isset($rows[$row['user_id']])) {
                self::invalid('Duplicate user in forensic_rows.');
            }
            $rows[$row['user_id']] = $row;
        }
        ksort($rows, SORT_NUMERIC);
        $report['forensic_rows'] = array_values($rows);

        return $report;
    }

    private static function fields(mixed $object, array $required, array $optional = []): array
    {
        if (!$object instanceof stdClass) {
            self::invalid('Expected a forensic diagnostic object.');
        }
        $data = get_object_vars($object);
        if (array_diff($required, array_keys($data)) || array_diff(array_keys($data), [...$required, ...$optional])) {
            self::invalid('Missing or unexpected forensic diagnostic field.');
        }
        ksort($data, SORT_STRING);

        return $data;
    }

    private static function integer(mixed $value, string $field, int $min, int $max): void
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            self::invalid("Invalid $field.");
        }
    }

    private static function nullableNumber(mixed $value, string $field, float|int $min, float|int $max): void
    {
        if ($value === null) {
            return;
        }
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)
            || $value < $min || $value > $max) {
            self::invalid("Invalid $field.");
        }
    }

    private static function choice(mixed $value, string $field, array $choices): void
    {
        if (!in_array($value, $choices, true)) {
            self::invalid("Invalid $field.");
        }
    }

    private static function time(mixed $value): CarbonImmutable
    {
        if (is_string($value) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/', $value)) {
            $date = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $value, 'UTC');
            if ($date && $date->format('Y-m-d\TH:i:s\Z') === $value) {
                return $date;
            }
        }
        self::invalid('Invalid UTC forensic window timestamp.');
    }

    private static function invalid(string $message): never
    {
        throw ValidationException::withMessages(['report' => $message]);
    }
}
