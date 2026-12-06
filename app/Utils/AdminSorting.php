<?php

namespace App\Utils;

use App\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Model;

final class AdminSorting
{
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
                || !in_array($item['id'] ?? null, $fields, true)
                || !in_array($item['desc'] ?? null, [true, false, 1, 0, '1', '0'], true)) {
                throw new ApiException('排序参数有误');
            }

            $normalized[] = [$item['id'], $item['desc'] ? 'DESC' : 'ASC'];
        }

        return $normalized;
    }
}
