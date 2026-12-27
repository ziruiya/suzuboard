<?php

namespace App\Utils;

use App\Services\Plugin\HookManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

class Helper
{
    private const SUBSCRIPTION_TOKEN_PATTERN = '/\A[a-f0-9]{32}\z/i';

    public static function validateSubscriptionToken(mixed $token): ?string
    {
        $validator = Validator::make(['token' => $token], [
            'token' => ['bail', 'required', 'string', 'regex:' . self::SUBSCRIPTION_TOKEN_PATTERN],
        ]);

        return $validator->fails() ? null : $validator->validated()['token'];
    }

    public static function uuidToBase64($uuid, $length)
    {
        return base64_encode(substr($uuid, 0, $length));
    }

    /**
     * SS2022 per-user key derivation — the dual-side decided formula
     * (F-N-13-30 / F-N-16-25, wave7-t2c; R2-P2-022 review §54 path (a)):
     *
     *   userKey = base64(SHA-256(ServerKey . ":" . UUID)[:userKeySize])
     *
     * ServerKey is the server-key string exactly as NodeConfigProjection
     * hands it to the node (ServerKeyResolver::effectiveKey). The node
     * kernels (xboard-node 4076f6c, sing-box + xray buildShadowsocks)
     * derive the per-user password with the identical formula, so the
     * password the panel issues is the password the node expects.
     * DEPLOY GATE (G-03): this derivation may only go live in the same
     * deployment window as the node build carrying 4076f6c — either
     * side alone breaks every SS2022 user on the flipped nodes.
     *
     * The previous form (base64 of the raw UUID prefix, uuidToBase64)
     * let anyone who knows a user UUID — it doubles as the password of
     * other protocols — derive the SS2022 password, and UUIDs that
     * differed only past the key size collided.
     */
    public static function ss2022UserKey($serverKey, $uuid, $length)
    {
        return base64_encode(substr(hash('sha256', ($serverKey ?? '') . ':' . $uuid, true), 0, $length));
    }

    /**
     * @deprecated FIX-P1 / D-P1-02: the legacy SS2022 server-key
     * derivation (base64 of an MD5-of-timestamp prefix — enumerable
     * by anyone who roughly knows a node's creation time).
     *
     * ACCEPTANCE-ONLY: the only live caller permitted is
     * ServerKeyResolver, which uses this solely to recognise the
     * legacy key of a not-yet-backfilled node, and only while the
     * ss2022.accept_legacy_key switch is on (default during the
     * staged backfill). Never use it to generate or issue a key:
     * new key material comes exclusively from
     * ServerKeyResolver::generateStoredKey() (random_bytes). The
     * frozen 2025_01_05 migration also references this method for
     * its historical data move; that recorded call is not a live
     * generation path. This method is deleted at closeout, once
     * every shadowsocks node carries a stored key and the switch
     * has been turned off.
     */
    public static function getServerKey($timestamp, $length)
    {
        // F-P-34-28: the accept_legacy_key switch is enforced here, in
        // the derivation itself, not only by caller discipline. With
        // the switch off, no code path -- present or future -- can
        // obtain the enumerable legacy key from this method.
        $accepted = true;
        try {
            if (function_exists('config')) {
                $accepted = config('ss2022.accept_legacy_key', true);
            }
        } catch (\Throwable) {
            $accepted = true;
        }
        if ($accepted === false) {
            throw new \RuntimeException(
                'Helper::getServerKey: legacy SS2022 key derivation is disabled '
                . '(ss2022.accept_legacy_key is off); refusing to derive an enumerable key.'
            );
        }
        return base64_encode(substr(md5($timestamp), 0, $length));
    }

    public static function guid($format = false)
    {
        if (function_exists('com_create_guid') === true) {
            return md5(trim(com_create_guid(), '{}'));
        }
        $data = openssl_random_pseudo_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40); // set version to 0100
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80); // set bits 6-7 to 10
        if ($format) {
            return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
        }
        return md5(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4)) . '-' . time());
    }

    public static function generateOrderNo(): string
    {
        // F-P-34-30: the old suffix was microtime digits + mt_rand(10000,
        // 99999) — the time part is public knowledge and the random part
        // was ~17 bits from a non-crypto PRNG, so order numbers were
        // enumerable. Keep the sortable date prefix and overall shape
        // (26 chars, fits trade_no varchar(36)) but draw the whole
        // 12-digit suffix from a CSPRNG (~40 bits).
        return date('YmdHms') . str_pad((string) random_int(0, 999999999999), 12, '0', STR_PAD_LEFT);
    }

    public static function exchange($from, $to)
    {
        // F-P-34-32: encode the currency codes, bound the wait, and
        // return null (distinguishable from a real rate) when the
        // upstream is unreachable or its payload is malformed, instead
        // of hanging the request or emitting warnings + null implicitly.
        $url = 'https://api.exchangerate.host/latest?symbols=' . urlencode((string) $to) . '&base=' . urlencode((string) $from);
        $context = stream_context_create(['http' => ['timeout' => 5]]);
        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            return null;
        }
        $result = json_decode($raw, true);
        $rate = is_array($result) ? ($result['rates'][$to] ?? null) : null;
        return is_numeric($rate) ? $rate + 0 : null;
    }

    public static function randomChar($len, $special = false)
    {
        $chars = array(
            "a", "b", "c", "d", "e", "f", "g", "h", "i", "j", "k",
            "l", "m", "n", "o", "p", "q", "r", "s", "t", "u", "v",
            "w", "x", "y", "z", "A", "B", "C", "D", "E", "F", "G",
            "H", "I", "J", "K", "L", "M", "N", "O", "P", "Q", "R",
            "S", "T", "U", "V", "W", "X", "Y", "Z", "0", "1", "2",
            "3", "4", "5", "6", "7", "8", "9"
        );

        if ($special) {
            $chars = array_merge($chars, array(
                "!", "@", "#", "$", "?", "|", "{", "/", ":", ";",
                "%", "^", "&", "*", "(", ")", "-", "_", "[", "]",
                "}", "<", ">", "~", "+", "=", ",", "."
            ));
        }

        // F-P-34-29: this helper feeds invite codes, coupon codes and
        // payment uuids, so it must draw from a CSPRNG. shuffle() and
        // mt_rand() are predictable and are no longer used here.
        $charsLen = count($chars) - 1;
        $str = '';
        for ($i = 0; $i < $len; $i++) {
            $str .= $chars[random_int(0, $charsLen)];
        }
        return $str;
    }

    public static function wrapIPv6($addr) {
        if (filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return "[$addr]";
        } else {
            return $addr;
        }
    }

    public static function multiPasswordVerify($algo, $salt, $password, $hash)
    {
        // F-P-34-31: constant-time comparison for every legacy digest
        // branch, matching TokenMatcher's discipline in this codebase.
        switch($algo) {
            case 'md5': return hash_equals((string) $hash, md5($password));
            case 'sha256': return hash_equals((string) $hash, hash('sha256', $password));
            case 'md5salt': return hash_equals((string) $hash, md5($password . $salt));
            case 'sha256salt': return hash_equals((string) $hash, hash('sha256', $password . $salt));
            default: return password_verify($password, $hash);
        }
    }

    public static function emailSuffixVerify($email, $suffixs)
    {
        $suffix = substr(strrchr($email, '@') ?: '', 1);
        if (!$suffix) {
            return false;
        }

        $normalizeDomain = static function (string $domain): string {
            $domain = trim($domain);
            $ascii = idn_to_ascii(
                $domain,
                IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_NONTRANSITIONAL_TO_ASCII,
                INTL_IDNA_VARIANT_UTS46
            );

            return $ascii === false ? mb_strtolower($domain, 'UTF-8') : strtolower($ascii);
        };

        if (!is_array($suffixs)) {
            $suffixs = preg_split('/,/', $suffixs) ?: [];
        }

        return in_array(
            $normalizeDomain($suffix),
            array_map($normalizeDomain, $suffixs),
            true
        );
    }

    public static function trafficConvert(float $byte)
    {
        $kb = 1024;
        $mb = 1048576;
        $gb = 1073741824;
        if ($byte > $gb) {
            return round($byte / $gb, 2) . ' GB';
        } else if ($byte > $mb) {
            return round($byte / $mb, 2) . ' MB';
        } else if ($byte > $kb) {
            return round($byte / $kb, 2) . ' KB';
        } else if ($byte < 0) {
            return 0;
        } else {
            return round($byte, 2) . ' B';
        }
    }

    public static function getSubscribeUrl(string $token, $subscribeUrl = null, $user = null)
    {
        $path = route('client.subscribe', ['token' => $token], false);

        if ($subscribeUrl) {
            $finalUrl = rtrim($subscribeUrl, '/') . $path;
            return HookManager::filter('subscribe.url', $finalUrl);
        }

        // S4 (council3 verdict 2026-12-19 section 2.2): render the
        // subscribe host from the domain-pool registry by the user's
        // cohort (PRIMARY ACTIVE label only, cache TTL <= 60s inside
        // SubscribeUrlRenderer). Explicit fallback contract: no user,
        // no cohort, no issuable registry name, or any registry error
        // falls through to the legacy subscribe_url behaviour below —
        // this path never throws and never blanks the link.
        $poolBase = self::poolSubscribeBaseUrl($token, $user);
        if ($poolBase !== null) {
            $finalUrl = rtrim(self::replaceByPattern($poolBase), '/') . $path;
            return HookManager::filter('subscribe.url', $finalUrl);
        }
        
        $urlString = (string)admin_setting('subscribe_url', '');
        $subscribeUrlList = $urlString ? explode(',', $urlString) : [];
        
        if (empty($subscribeUrlList)) {
            // F-TP-21-05: url($path) follows the current request root,
            // whose host an attacker controls via the Host header - the
            // token-bearing subscribe link must never be built from it
            // (same red line as FIX-P11). Fall back to the server-side
            // configured app.url instead; with no request present this
            // matches the previous url() result for the canonical host.
            $base = rtrim((string) config('app.url', ''), '/');
            return HookManager::filter('subscribe.url', $base . $path);
        }
        
        $selectedUrl = self::replaceByPattern(Arr::random($subscribeUrlList));
        $finalUrl = rtrim($selectedUrl, '/') . $path;
        
        return HookManager::filter('subscribe.url', $finalUrl);
    }


    /**
     * Pool-registry subscribe base URL for a token's owner, or null
     * when the legacy fallback applies. $user may be a User model, a
     * user id, or null (resolved from the token).
     */
    private static function poolSubscribeBaseUrl(string $token, $user = null): ?string
    {
        try {
            $userId = null;
            if (is_int($user)) {
                $userId = $user;
            } elseif (is_object($user) && isset($user->id)) {
                $userId = (int) $user->id;
            } else {
                $found = \App\Models\User::query()->where('token', $token)->first();
                $userId = $found ? (int) $found->id : null;
            }
            if ($userId === null) {
                return null;
            }
            return app(\App\Services\Pool\SubscribeUrlRenderer::class)->baseUrlForUser($userId);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * F-F-03-20 semantic layer (wave7-t2a2-008, verdict 2026-12-25): decide
     * whether the request Host may be used verbatim as the subscription
     * DIRECT-rule domain.
     *
     * Trusted iff the host (port stripped, case-insensitive) is a member of
     * the domain-pool registry (pool_labels rows in state ACTIVE - the
     * registry is the single source of truth) OR of the administrator
     * subscribe_url list. The registry is read at build time, deliberately
     * uncached, so registry changes take effect on the next build.
     *
     * Fail-open contract: when the registry cannot be read (table missing,
     * DB error) or contains no ACTIVE name, the pre-existing behaviour is
     * kept (a syntactically valid Host is used) and the fallback is logged -
     * a registry fault must never silently drop DIRECT rules.
     *
     * Untrusted hosts fall back to the host of the trusted subscribe URL,
     * exactly like the existing syntax/port failures.
     */
    public static function trustedSubscribeDomain($hostHeader, string $subsURL): string
    {
        $fallback = parse_url($subsURL, PHP_URL_HOST) ?: '';
        if (!is_string($hostHeader) || !preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?(?::\d{1,5})?$/D', $hostHeader)) {
            return $fallback;
        }
        if (preg_match('/:(\d+)$/', $hostHeader, $portMatch) && ((int) $portMatch[1] < 1 || (int) $portMatch[1] > 65535)) {
            return $fallback;
        }
        $host = strtolower((string) preg_replace('/:\d+$/', '', $hostHeader));

        try {
            if (!\Illuminate\Support\Facades\Schema::hasTable('pool_labels')) {
                throw new \RuntimeException('pool registry table missing');
            }
            $poolHosts = \App\Models\PoolLabel::query()
                ->where('state', \App\Models\PoolLabel::STATE_ACTIVE)
                ->pluck('fqdn')
                ->map(fn ($fqdn) => strtolower((string) $fqdn))
                ->all();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('subscribe domain registry unreadable, fail-open to legacy host behaviour', [
                'exception_type' => $e::class,
                'host' => $host,
            ]);
            return $hostHeader;
        }

        if ($poolHosts === []) {
            \Illuminate\Support\Facades\Log::info('subscribe domain registry empty, fail-open to legacy host behaviour', ['host' => $host]);
            return $hostHeader;
        }

        $adminHosts = [];
        foreach (explode(',', (string) admin_setting('subscribe_url', '')) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $adminHost = parse_url(str_contains($entry, '://') ? $entry : 'https://' . $entry, PHP_URL_HOST);
            if ($adminHost) {
                $adminHosts[] = strtolower($adminHost);
            }
        }

        if (in_array($host, array_merge($poolHosts, $adminHosts), true)) {
            return $hostHeader;
        }

        \Illuminate\Support\Facades\Log::info('subscribe domain host not in pool registry or admin list, falling back to trusted subscribe host', ['host' => $host]);
        return $fallback;
    }

    public static function randomPort($range): int {
        $portRange = explode('-', (string) $range, 2);
        $min = (int) ($portRange[0] ?? 0);
        $max = (int) ($portRange[1] ?? $portRange[0] ?? 0);
        if ($min > $max) {
            [$min, $max] = [$max, $min];
        }
        // F-P-34-33: clamp to the bindable range and say so — an
        // out-of-range configured interval used to hand back ports
        // that can never be bound (or 0) with no trace.
        $clampedMin = max(1, min(65535, $min));
        $clampedMax = max(1, min(65535, $max));
        if ($clampedMin !== $min || $clampedMax !== $max) {
            \Illuminate\Support\Facades\Log::warning('Helper::randomPort range clamped to 1-65535', ['range' => $range]);
            [$min, $max] = [$clampedMin, $clampedMax];
            if ($min > $max) {
                [$min, $max] = [$max, $min];
            }
        }
        return random_int($min, $max);
    }

    public static function base64EncodeUrlSafe($data)
    {
        $encoded = base64_encode($data);
        return str_replace(['+', '/', '='], ['-', '_', ''], $encoded);
    }

    /**
     * 根据规则替换域名中对应的字符串
     *
     * @param string $input 用户输入的字符串
     * @return string 替换后的字符串
     */
    public static function replaceByPattern($input)
    {
        $patterns = [
            '/\[(\d+)-(\d+)\]/' => function ($matches) {
                $min = intval($matches[1]);
                $max = intval($matches[2]);
                if ($min > $max) {
                    list($min, $max) = [$max, $min];
                }
                $randomNumber = rand($min, $max);
                return $randomNumber;
            },
            '/\[uuid\]/' => function () {
                return  self::guid(true);
            }
        ];
        foreach ($patterns as $pattern => $callback) {
            $input = preg_replace_callback($pattern, $callback, $input);
        }
        return $input;
    }

    public static function getIpByDomainName($domain) {
        return gethostbynamel($domain) ?: [];
    }
    
    public static function getTlsFingerprint($utls = null)
    {

        if (is_array($utls) || is_object($utls)) {
            if (!data_get($utls, 'enabled')) {
                return null;
            }
            $fingerprint = data_get($utls, 'fingerprint', 'chrome');
            if ($fingerprint !== 'random') {
                return $fingerprint;
            }
        }

        $fingerprints = ['chrome', 'firefox', 'safari', 'ios', 'edge', 'qq'];
        return Arr::random($fingerprints);
    }

    public static function normalizeEchSettings($ech = null): ?array
    {
        if (!is_array($ech) && !is_object($ech)) {
            return null;
        }

        if (!data_get($ech, 'enabled')) {
            return null;
        }

        return array_filter([
            'enabled' => true,
            'config' => self::trimToNull(data_get($ech, 'config')),
            'query_server_name' => self::trimToNull(data_get($ech, 'query_server_name')),
            'key' => self::trimToNull(data_get($ech, 'key')),
            'key_path' => self::trimToNull(data_get($ech, 'key_path')),
            'config_path' => self::trimToNull(data_get($ech, 'config_path')),
        ], static fn($value) => $value !== null);
    }

    public static function toMihomoEchConfig(?string $config): ?string
    {
        $config = self::trimToNull($config);
        if (!$config) {
            return null;
        }

        if (str_starts_with($config, '-----BEGIN')) {
            if (preg_match('/-----BEGIN ECH CONFIGS-----\s*(.*?)\s*-----END ECH CONFIGS-----/s', $config, $matches)) {
                return preg_replace('/\s+/', '', $matches[1]);
            }
            return null;
        }

        return preg_replace('/\s+/', '', $config);
    }

    public static function trimToNull($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        return $value === '' ? null : $value;
    }

    public static function encodeURIComponent($str) {
        $revert = array('%21'=>'!', '%2A'=>'*', '%27'=>"'", '%28'=>'(', '%29'=>')');
        return strtr(rawurlencode($str), $revert);
    }

    public static function getEmailSuffix(): array|bool
    {
        $suffix = admin_setting('email_whitelist_suffix', Dict::emailWhitelistSuffixDefault());
        if (!is_array($suffix)) {
            return preg_split('/,/', $suffix);
        }
        return $suffix;
    }
    
    /**
     * convert the transfer_enable to GB
     * @param float $transfer_enable
     * @return float
     */
    public static function transferToGB(float $transfer_enable): float
    {
        return $transfer_enable / 1073741824;
    }

    /**
     * 转义 Telegram Markdown 特殊字符
     * @param string $text
     * @return string
     */
    public static function escapeMarkdown(string $text): string
    {
        return str_replace(['_', '*', '`', '['], ['\_', '\*', '\`', '\['], $text);
    }
}
