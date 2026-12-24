<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class SubscribeTemplate extends Model
{
    protected $table = 'v2_subscribe_templates';
    // D-P1-20: allow-list; the primary key is never mass-assignable.
    protected $fillable = ['name', 'content'];
    protected $casts = [
        'name' => 'string',
        'content' => 'string',
    ];

    private static string $cachePrefix = 'subscribe_template:';

    public static function getContent(string $name): ?string
    {
        $cacheKey = self::$cachePrefix . $name;

        return Cache::store('redis')->remember($cacheKey, 3600, function () use ($name) {
            return self::where('name', $name)->value('content');
        });
    }

    public static function setContent(string $name, ?string $content): void
    {
        self::updateOrCreate(
            ['name' => $name],
            ['content' => $content]
        );
        Cache::store('redis')->forget(self::$cachePrefix . $name);
    }

    public static function getAllContents(): array
    {
        // F-P-14-15: read through getContent() so this bulk path and
        // the single-name path share one cache generation instead of
        // diverging (direct pluck bypassed the redis cache entirely).
        $contents = [];
        foreach (self::pluck('name') as $name) {
            $contents[$name] = self::getContent($name);
        }
        return $contents;
    }

    public static function flushCache(string $name): void
    {
        Cache::store('redis')->forget(self::$cachePrefix . $name);
    }
}
