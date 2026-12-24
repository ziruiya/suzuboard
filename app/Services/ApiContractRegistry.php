<?php

namespace App\Services;

class ApiContractRegistry
{
    public function all(): array
    {
        // F-P-15-11: a missing config key must not TypeError the array return.
        return config('api-contracts') ?? [];
    }

    public function sensitive(): array
    {
        return array_filter($this->all(), fn ($entry) => is_array($entry) && ($entry['field_policy'] ?? null) === 'full');
    }

    public function find(string $name): ?array
    {
        return $this->all()[$name] ?? null;
    }

    /** removed_fields lists tombstones; retain their prior deprecation records. */
    public function validate(?array $entries = null): array
    {
        $problems = [];
        foreach ($entries ?? $this->all() as $key => $entry) {
            $name = $entry['name'] ?? $key;
            $policy = $entry['field_policy'] ?? null;
            if (!in_array($policy, ['full', 'registered-only'], true)) {
                $problems[] = "$name: invalid field_policy";
            }
            $required = ['name', 'methods', 'path', 'auth_subject'];
            if ($policy === 'full') {
                array_push($required, 'object_authorization', 'status_codes', 'write_idempotency', 'compat_version', 'response_fields');
            }
            foreach ($required as $dimension) {
                $value = $entry[$dimension] ?? null;
                $list = in_array($dimension, ['methods', 'status_codes', 'response_fields'], true);
                if ($list ? !is_array($value) || !$value : !is_string($value) || trim($value) === '') {
                    $problems[] = "$name: missing or invalid $dimension";
                }
            }
            $records = $entry['deprecated_fields'] ?? null;
            if (!is_array($records)) {
                $problems[] = "$name: missing deprecated_fields";
                $records = [];
            }
            $deprecated = [];
            foreach ($records as $record) {
                if (empty($record['field']) || empty($record['since']) || empty($record['removal_version'])) {
                    $problems[] = "$name: incomplete deprecation";
                    continue;
                }
                $deprecated[] = $record['field'];
            }
            $removed = $entry['removed_fields'] ?? [];
            foreach ((array) ($entry['response_fields'] ?? []) as $field) {
                if (is_array($field) && (($field['status'] ?? '') === 'removed' || !empty($field['removed']))) {
                    $removed[] = $field['field'] ?? $field['name'] ?? '';
                }
            }
            foreach ($removed as $field) {
                if (!in_array($field, $deprecated, true)) {
                    $problems[] = "$name: $field removed without deprecation";
                }
            }
        }
        return $problems;
    }
}
