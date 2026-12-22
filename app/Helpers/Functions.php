<?php
use App\Support\Setting;

if (!function_exists('admin_setting')) {
    /**
     * 获取或保存配置参数.
     *
     * @param  string|array  $key
     * @param  mixed  $default
     * @return App\Support\Setting|mixed
     */
    function admin_setting($key = null, $default = null)
    {
        $setting = app(Setting::class);

        if ($key === null) {
            return $setting->toArray();
        }

        if (is_array($key)) {
            $setting->save($key);
            return '';
        }

        $default = config('suzu.' . $key) ?? $default;
        return $setting->get($key) ?? $default;
    }
}

if (!function_exists('subscribe_template')) {
    /**
     * Get subscribe template content by protocol name.
     */
    function subscribe_template(string $name): ?string
    {
        return \App\Models\SubscribeTemplate::getContent($name);
    }
}

if (!function_exists('admin_settings_batch')) {
    /**
     * 批量获取配置参数，性能优化版本
     *
     * @param array $keys 配置键名数组
     * @return array 返回键值对数组
     */
    function admin_settings_batch(array $keys): array
    {
        return app(Setting::class)->getBatch($keys);
    }
}

if (!function_exists('source_base_url')) {
    /**
     * 获取来源基础URL：仅采信与请求同源的Referer，否则用请求自身的Host
     * @param string $path
     * @return string
     */
    function source_base_url(string $path = ''): string
    {
        $baseUrl = '';
        $referer = request()->header('Referer');

        // F-P-03-46: the Referer header is fully attacker-controlled.
        // It used to be trusted blindly as the base for outbound links
        // (including the payment return_url origin persisted by
        // PaymentService), so any request could poison generated
        // links to an attacker domain, with any scheme. Trust a
        // Referer origin ONLY when it is same-origin with the request
        // itself: scheme http/https and host equal to the request
        // Host. That preserves the legitimate flow (the SPA calling
        // from one of this site's own distribution names, where
        // Referer and Host agree) and discards cross-origin poison.
        // Anything else falls back to the request's own
        // scheme + host — the more trustworthy source, now first in
        // effect whenever the Referer is absent or foreign.
        if ($referer) {
            $parsedUrl = parse_url($referer);
            $requestHost = strtolower((string) request()->getHost());
            if (isset($parsedUrl['scheme'], $parsedUrl['host'])
                && in_array(strtolower((string) $parsedUrl['scheme']), ['http', 'https'], true)
                && strtolower((string) $parsedUrl['host']) === $requestHost
                && !isset($parsedUrl['user']) && !isset($parsedUrl['pass'])) {
                $baseUrl = $parsedUrl['scheme'] . '://' . $parsedUrl['host'];
                if (isset($parsedUrl['port'])) {
                    $baseUrl .= ':' . $parsedUrl['port'];
                }
            }
        }

        if (!$baseUrl) {
            $baseUrl = request()->getSchemeAndHttpHost();
        }

        $baseUrl = rtrim($baseUrl, '/');
        $path = ltrim($path, '/');
        return $baseUrl . '/' . $path;
    }
}
