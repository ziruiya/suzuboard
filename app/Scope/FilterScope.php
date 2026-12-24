<?php

namespace App\Scope;

use Illuminate\Database\Eloquent\Builder;

trait FilterScope
{
    public function scopeSetFilterAllowKeys($builder, ...$allowKeys)
    {
        $allowKeys = implode(',', $allowKeys);
        if (!$allowKeys) return $builder;
        $request = request();
        $request->validate([
            'filter.*.key' => "required|in:{$allowKeys}",
            'filter.*.condition' => 'required|in:in,is,not,like,lt,gt',
            // F-P-15-10: the `in` condition feeds whereIn(), whose contract
            // is an array; validate that here instead of letting a scalar
            // reach the query builder with undefined behaviour.
            'filter.*.value' => ['required', function ($attribute, $value, $fail) use ($request) {
                $index = explode('.', $attribute)[1] ?? null;
                if ($index !== null && $request->input("filter.{$index}.condition") === 'in' && !is_array($value)) {
                    $fail('The filter value must be an array when the condition is in.');
                }
            }]
        ]);
        $filters = $request->input('filter');
        if ($filters) {
            foreach ($filters as $k => $filter) {
                if ($filter['condition'] === 'in') {
                    $builder->whereIn($filter['key'], $filter['value']);
                    continue;
                }
                if ($filter['condition'] === 'is') {
                    $builder->where($filter['key'], $filter['value']);
                    continue;
                }
                if ($filter['condition'] === 'not') {
                    $builder->where($filter['key'], '!=', $filter['value']);
                    continue;
                }
                if ($filter['condition'] === 'gt') {
                    $builder->where($filter['key'], '>', $filter['value']);
                    continue;
                }
                if ($filter['condition'] === 'lt') {
                    $builder->where($filter['key'], '<', $filter['value']);
                    continue;
                }
                if ($filter['condition'] === 'like') {
                    // F-P-15-09: escape LIKE wildcards in the user value so
                    // the filter stays a literal substring match; a bare
                    // '%' or '_' must not widen it to a full-table match.
                    // The ESCAPE clause is spelled out below: backslash is only the default in MySQL.
                    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], (string) $filter['value']);
                    $grammar = $builder->getQuery()->getGrammar();
                    $driver = $builder->getModel()->getConnection()->getDriverName();
                    $escapeLiteral = $driver === 'mysql' ? '\\\\' : '\\';
                    $builder->whereRaw($grammar->wrap($filter['key']) . " LIKE ? ESCAPE '" . $escapeLiteral . "'", ["%{$escaped}%"]);
                    continue;
                }
            }
        }
        return $builder;
    }
}