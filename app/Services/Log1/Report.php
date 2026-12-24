<?php

namespace App\Services\Log1;

use App\Models\Server;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use stdClass;

final class Report
{
    private const LARGE = 9007199254740991;
    private const COUNTER = 4294967295;

    public static function parse(stdClass $body, CarbonImmutable $received): array
    {
        $report = self::fields($body, [
            'type', 'machine_id', 'token', 'node_id', 'agent_generation', 'window_start_utc',
            'window_end_utc', 'dropped_total', 'observed_connections', 'user_node_rows',
            'node_auth_rows', 'category_rows',
        ]);
        if ($report['type'] !== 'diag.m1.v1') {
            self::invalid('Unsupported diagnostic type.');
        }
        foreach (['machine_id', 'node_id', 'agent_generation'] as $field) {
            self::integer($report[$field], $field, $field === 'agent_generation' ? 0 : 1, 2147483647);
        }
        if (!is_string($report['token']) || $report['token'] === '' || strlen($report['token']) > 255) {
            self::invalid('Invalid machine credentials.');
        }
        self::integer($report['dropped_total'], 'dropped_total', 0, self::LARGE);
        self::integer($report['observed_connections'], 'observed_connections', 0, self::LARGE);

        $start = self::time($report['window_start_utc']);
        $end = self::time($report['window_end_utc']);
        if ($start->minute % 5 || $start->second !== 0 || !$end->eq($start->addMinutes(5))
            || $start->lt(Retention::cutoff($received, 7)) || $end->gt($received->addMinutes(5))) {
            self::invalid('Invalid or expired five-minute window.');
        }
        $report['window_start_utc'] = $start->toDateTimeString();
        $report['window_end_utc'] = $end->toDateTimeString();

        $report['user_node_rows'] = self::rows($report['user_node_rows'], 'user_node_rows', config('log1.max_users'), function ($row) {
            $row = self::fields($row, ['user_id', ...Schema::USER_COUNTS, ...Schema::BYTES,
                'active_average', 'observed_seconds', 'sample_quality']);
            self::integer($row['user_id'], 'user_id', 1, self::LARGE);
            foreach (Schema::USER_COUNTS as $field) {
                self::integer($row[$field], $field, 0, self::COUNTER);
            }
            foreach (Schema::BYTES as $field) {
                self::integer($row[$field], $field, 0, 100000000000000);
            }
            self::integer($row['observed_seconds'], 'observed_seconds', 1, 300);
            self::choice($row['sample_quality'], 'sample_quality', ['full', 'degraded']);
            $average = $row['active_average'];
            if ((!is_float($average) && !is_int($average)) || $average < 0 || $average > 999999.99
                || $average > $row['active_peak'] || round($average, 2) != $average
                || ($row['sample_quality'] === 'full' && $row['observed_seconds'] !== 300)
                || $row['short_connection_count'] > $row['connections_closed']
                || $row['connect_error_count'] > $row['connections_opened']
                || $row['concurrent_source_count'] > min($row['active_peak'], $row['distinct_client_ip_count'])
                || $row['client_ip_churn_count'] > $row['distinct_client_ip_count']
                || max($row['connections_opened'], $row['connections_closed'], $row['active_peak'],
                    $row['bytes_up'], $row['bytes_down']) === 0) {
                self::invalid('Inconsistent user-node counters.');
            }
            $row['active_average'] = number_format($average, 2, '.', '');

            return [$row['user_id'], $row];
        }, SORT_NUMERIC);
        $report['node_auth_rows'] = self::rows($report['node_auth_rows'], 'node_auth_rows', (count(Server::VALID_TYPES) + count(Server::TYPE_ALIASES)) * count(Schema::RESULTS), function ($row) {
            $row = self::fields($row, ['inbound_protocol', 'result_class', 'auth_rejected_count', 'connections_total']);
            self::choice($row['inbound_protocol'], 'inbound_protocol', [...Server::VALID_TYPES, ...array_keys(Server::TYPE_ALIASES)]);
            self::choice($row['result_class'], 'result_class', Schema::RESULTS);
            self::integer($row['connections_total'], 'connections_total', 1, self::COUNTER);
            self::integer($row['auth_rejected_count'], 'auth_rejected_count', 0, $row['connections_total']);

            return [$row['inbound_protocol'] . '/' . $row['result_class'], $row];
        });
        $report['category_rows'] = self::rows($report['category_rows'], 'category_rows', count(Schema::CATEGORIES), function ($row) {
            $row = self::fields($row, ['category', ...Schema::CATEGORY_COUNTS, 'asn_table_version']);
            self::choice($row['category'], 'category', Schema::CATEGORIES);
            self::integer($row['asn_table_version'], 'asn_table_version', 1, 2147483647);
            foreach (Schema::CATEGORY_COUNTS as $field) {
                self::integer($row[$field], $field, 0, self::LARGE);
            }

            return [$row['category'], $row];
        });
        if (count(array_unique(array_column($report['category_rows'], 'asn_table_version'))) > 1) {
            self::invalid('A report has one ASN table version.');
        }

        return $report;
    }

    private static function fields(mixed $object, array $fields): array
    {
        if (!$object instanceof stdClass) {
            self::invalid('Expected a diagnostic object.');
        }
        $data = get_object_vars($object);
        if (count($data) !== count($fields) || array_diff($fields, array_keys($data))) {
            self::invalid('Missing or unexpected diagnostic field.');
        }
        ksort($data, SORT_STRING);

        return $data;
    }

    private static function rows(mixed $rows, string $field, int $max, callable $validate, int $sort = SORT_STRING): array
    {
        if (!is_array($rows) || count($rows) > $max) {
            self::invalid("Invalid $field list.");
        }
        $result = [];
        foreach ($rows as $row) {
            [$key, $data] = $validate($row);
            if (isset($result[$key])) {
                self::invalid("Duplicate key in $field.");
            }
            $result[$key] = $data;
        }
        ksort($result, $sort);

        return array_values($result);
    }

    private static function integer(mixed $value, string $field, int $min, int $max): void
    {
        if (!is_int($value) || $value < $min || $value > $max) {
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
        self::invalid('Invalid UTC window timestamp.');
    }

    private static function invalid(string $message): never
    {
        throw ValidationException::withMessages(['report' => $message]);
    }
}
