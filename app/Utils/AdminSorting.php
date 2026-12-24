<?php

namespace App\Utils;

use App\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Model;

final class AdminSorting
{
    // FIX2-P3 (P3-2): credential / secret columns must never be sortable.
    // Sorting by a secret column leaks its relative order (and, through
    // paginated probing, its value) even though the column itself is
    // hidden from serialization. AdminSorting is shared by the User and
    // Order admin controllers (the only callers); v2_order carries no
    // credential columns, so a global denylist -- rather than a
    // per-model allowlist -- preserves every previously legal sort on
    // both tables (including computed aliases such as total_used, which
    // are passed in as caller-supplied $aliases) while closing the
    // credential columns on any table, present or future. A denied
    // column fails exactly like an unknown one: ApiException('排序参数有误').
    private const DENIED_COLUMNS = [
        'password', 'password_algo', 'password_salt', 'token',
        'prev_token_hash', 'uuid', 'remember_token',
    ];

    // F-P-34-24: the header comment promises credential columns are
    // denied "on any table, present or future", which a fixed list of
    // seven names cannot keep (access_token, api_secret, ...). Deny by
    // credential-shaped name patterns as well; the exact list above
    // stays for names the patterns do not cover (uuid).
    private const DENIED_PATTERNS = [
        '/password/', '/passwd/', '/secret/', '/token/', '/credential/',
        '/api_?key/', '/private_?key/', '/access_?key/', '/auth_?key/',
        '/session_?key/', '/encryption_?key/', '/signing_?key/',
    ];

    private static function isDenied(mixed $field): bool
    {
        if (!is_string($field)) {
            return false;
        }
        $base = str_contains($field, '.')
            ? substr($field, strrpos($field, '.') + 1)
            : $field;
        $name = strtolower($base);
        if (in_array($name, self::DENIED_COLUMNS, true)) {
            return true;
        }
        foreach (self::DENIED_PATTERNS as $pattern) {
            if (preg_match($pattern, $name)) {
                return true;
            }
        }
        return false;
    }

    public static function normalize(mixed $sort, mixed $direction, Model $model, array $aliases = []): array
    {
        if (is_string($sort) && in_array($direction, ['ASC', 'DESC'], true)) {
            $sort = [['id' => $sort, 'desc' => $direction === 'DESC']];
        }

        if (!is_array($sort)) {
            throw new ApiException('排序参数有误');
        }

        if ($sort === []) {
            return [];
        }

        $columns = $model->getConnection()->getSchemaBuilder()->getColumnListing($model->getTable());
        $fields = array_merge($columns, array_map($model->qualifyColumn(...), $columns), $aliases);
        $normalized = [];

        foreach ($sort as $item) {
            if (!is_array($item)
                || self::isDenied($item['id'] ?? null)
                || !in_array($item['id'] ?? null, $fields, true)
                || !in_array($item['desc'] ?? null, [true, false, 1, 0, '1', '0'], true)) {
                throw new ApiException('排序参数有误');
            }

            $normalized[] = [$item['id'], $item['desc'] ? 'DESC' : 'ASC'];
        }

        return $normalized;
    }
}
