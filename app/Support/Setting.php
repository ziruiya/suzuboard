<?php

namespace App\Support;

use App\Models\Setting as SettingModel;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;

class Setting
{
    const CACHE_KEY = 'admin_settings';

    private ?array $loadedSettings = null; // 请求内缓存
    private bool $loadAttempted = false;

    /**
     * 获取配置.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $this->load();
        return Arr::get($this->loadedSettings ?? [], strtolower($key), $default);
    }

    /**
     * 设置配置信息.
     */
    public function set(string $key, mixed $value = null): bool
    {
        SettingModel::createOrUpdate(strtolower($key), $value);
        $this->flush();
        return true;
    }

    /**
     * 保存配置到数据库.
     */
    public function save(array $settings): bool
    {
        // F-P-34-17: wrap the batch in a transaction and flush the cache
        // even on failure, so a mid-batch exception cannot leave a
        // half-written mix of old/new settings behind a stale cache.
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($settings) {
                foreach ($settings as $key => $value) {
                    SettingModel::createOrUpdate(strtolower($key), $value);
                }
            });
        } catch (\Throwable $e) {
            $this->flush();
            throw $e;
        }
        $this->flush();
        return true;
    }

    /**
     * 删除配置信息
     */
    public function remove(string $key): bool
    {
        // F-P-34-15: every other accessor lowercases the key; remove()
        // must do the same or remove('Foo_Bar') silently deletes nothing.
        SettingModel::where('name', strtolower($key))->delete();
        $this->flush();
        return true;
    }

    /**
     * 更新单个设置项
     */
    public function update(string $key, $value): bool
    {
        return $this->set($key, $value);
    }
    
    /**
     * 批量获取配置项
     */
    public function getBatch(array $keys): array
    {
        $this->load();
        $result = [];
        
        foreach ($keys as $index => $item) {
            $isNumericIndex = is_numeric($index);
            $key = strtolower($isNumericIndex ? $item : $index);
            $default = $isNumericIndex ? config('suzu.' . $item) : (config('suzu.' . $key) ?? $item);
            
            $result[$item] = Arr::get($this->loadedSettings ?? [], $key, $default);
        }
        
        return $result;
    }
    
    /**
     * 将所有设置转换为数组
     */
    public function toArray(): array
    {
        $this->load();
        return $this->loadedSettings ?? [];
    }

    /**
     * 加载配置到请求内缓存
     */
    private function load(): void
    {
        if ($this->loadAttempted) {
            return;
        }

        $this->loadAttempted = true;
        try {
            $settings = Cache::store('redis')->rememberForever(self::CACHE_KEY, $this->loadFromDatabase(...));
        } catch (\Throwable $e) {
            \Log::warning('Settings cache unavailable; reading from database', ['exception_type' => $e::class]);
            try {
                $settings = $this->loadFromDatabase();
            } catch (\Throwable $e) {
                \Log::error('Site settings unavailable', ['exception_type' => $e::class]);
                return;
            }
        }

        foreach ($settings as $key => $value) {
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                // F-P-34-16: only JSON objects/arrays are structured
                // settings (createOrUpdate json_encodes arrays only).
                // A plain-text value that merely *parses* as a JSON
                // scalar ("123", "true", "null", "\"x\"") must keep its
                // stored string type — above all "null", which used to
                // decode to null and make get() fall back to defaults.
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $settings[$key] = $decoded;
                }
            }
        }
        $this->loadedSettings = $settings;
    }

    public function isAvailable(): bool
    {
        $this->load();
        return $this->loadedSettings !== null;
    }

    private function loadFromDatabase(): array
    {
        // F-P-34-16 (cont.): read the raw stored text. The model's
        // value accessor (getContentValue) pre-decodes JSON scalars
        // before load() ever sees them, so pluck('value') would hand
        // back bool/null for the stored strings "true"/"null".
        $settings = [];
        foreach (SettingModel::query()->get(['name', 'value']) as $row) {
            $settings[strtolower((string) $row->name)] = $row->getRawOriginal('value');
        }
        return $settings;
    }

    /**
     * 清空缓存
     */
    private function flush(): void
    {
        $this->loadedSettings = null;
        $this->loadAttempted = false;
        Cache::store('redis')->forget(self::CACHE_KEY);
    }
}
