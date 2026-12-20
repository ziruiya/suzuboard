<?php

namespace App\Traits;

/**
 * FIX-P10: shared column-name whitelist for admin filter/sort parameters.
 *
 * Request-supplied filter/sort "id" values are used as query column names.
 * Without a whitelist the filterable surface equals the whole table
 * (including columns that should never be probed). Controllers using this
 * trait declare their allowed columns explicitly; any filter/sort entry
 * whose column is not whitelisted (or whose shape is malformed) is
 * ignored, leaving the rest of the query untouched. Legitimate entries
 * behave exactly as before.
 */
trait AdminFilterWhitelist
{
    protected function isWhitelistedFilterColumn(mixed $field, array $allowedColumns): bool
    {
        return is_string($field) && in_array($field, $allowedColumns, true);
    }

    /**
     * Validate a "relation.field" filter name against a map of
     * relation => allowed fields. Returns [relation, field] or null.
     */
    protected function whitelistedRelationFilter(mixed $field, array $allowedRelations): ?array
    {
        if (!is_string($field) || !str_contains($field, '.')) {
            return null;
        }

        [$relation, $relationField] = explode('.', $field, 2);

        if (str_contains($relationField, '.')
            || !isset($allowedRelations[$relation])
            || !in_array($relationField, $allowedRelations[$relation], true)) {
            return null;
        }

        return [$relation, $relationField];
    }

    protected function isWhitelistedFilterField(mixed $field, array $allowedColumns, array $allowedRelations = []): bool
    {
        return $this->isWhitelistedFilterColumn($field, $allowedColumns)
            || $this->whitelistedRelationFilter($field, $allowedRelations) !== null;
    }
}
