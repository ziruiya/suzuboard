<?php
namespace App\Protocols;

use App\Utils\Helper;
use Illuminate\Support\Arr;
use App\Support\AbstractProtocol;
use App\Support\AiDomainSplit;
use App\Models\Server;
use App\Rules\SingBoxTemplate;
use Log;

class SingBox extends AbstractProtocol
{
    protected const HYSTERIA2_OBFUSCATION = ['salamander'];

    public $flags = ['sing-box', 'singbox', 'hiddify', 'sfm'];
    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
        Server::TYPE_TROJAN,
        Server::TYPE_VMESS,
        Server::TYPE_VLESS,
        Server::TYPE_HYSTERIA,
        Server::TYPE_TUIC,
        Server::TYPE_ANYTLS,
        Server::TYPE_SOCKS,
        Server::TYPE_HTTP,
    ];
    private $config;

    /** @var array<int, string> Clean-exit node tags for the AI split group. */
    private array $aiSplitTags = [];
    const DEFAULT_TEMPLATE_FILE = 'resources/rules/default.sing-box.json';

    /**
     * Subscription title emitted by the app layer (SingBox profile-title).
     *
     * Pinned to the neutral functional name on purpose: it must NOT be
     * derived from the app_name setting (site identity), so a site rename
     * can never leak into subscription metadata. The edge layer replaces
     * this value with the per-entrance name and hides this header; this
     * constant only surfaces if that layer is bypassed or fails, and the
     * edge hide stays in place as defense in depth.
     */
    protected const PROFILE_TITLE = '用户中心';

    /**
     * 多客户端协议支持配置
     */
    protected $protocolRequirements = [
        'sing-box' => [
            'vless' => [
                'base_version' => '1.5.0',
                'protocol_settings.flow' => [
                    'xtls-rprx-vision' => '1.5.0'
                ],
                'protocol_settings.tls' => [
                    '2' => '1.6.0' // Reality
                ],
                'protocol_settings.tls_settings.ech.enabled' => [
                    1 => '1.5.0'
                ],
                'protocol_settings.network' => [
                    'xhttp' => '9999.0.0'
                ]
            ],
            'vmess' => [
                'protocol_settings.tls_settings.ech.enabled' => [
                    1 => '1.5.0'
                ],
                'protocol_settings.network' => [
                    'xhttp' => '9999.0.0'
                ]
            ],
            'trojan' => [
                'protocol_settings.tls_settings.ech.enabled' => [
                    1 => '1.5.0'
                ],
                'protocol_settings.network' => [
                    'xhttp' => '9999.0.0'
                ]
            ],
            'hysteria' => [
                'base_version' => '1.5.0',
                'protocol_settings.version' => [
                    '2' => '1.5.0' // Hysteria 2
                ],
                'protocol_settings.tls.ech.enabled' => [
                    1 => '1.5.0'
                ]
            ],
            'tuic' => [
                'base_version' => '1.5.0',
                'protocol_settings.tls.ech.enabled' => [
                    1 => '1.5.0'
                ]
            ],
            'anytls' => [
                'base_version' => '1.12.0',
                'protocol_settings.tls.ech.enabled' => [
                    1 => '1.12.0'
                ]
            ],
            'socks' => [
                'protocol_settings.tls_settings.ech.enabled' => [
                    1 => '1.5.0'
                ]
            ],
            'http' => [
                'protocol_settings.tls_settings.ech.enabled' => [
                    1 => '1.5.0'
                ]
            ],
        ]
    ];

    public function handle()
    {
        $this->config = $this->loadConfig();
        $this->buildOutbounds();
        $this->applyAiSplitRouteRules();
        $this->applySubscribeDomainDirectRule();
        $this->adaptConfigForVersion();
        if (($this->config['route'] ?? null) === []) {
            $this->config['route'] = (object) [];
        }
        $user = $this->user;

        return response()
            ->json($this->config)
            ->header('profile-title', 'base64:' . base64_encode(self::PROFILE_TITLE))
            ->header('subscription-userinfo', "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}")
            ->header('profile-update-interval', (string) app(\App\Services\SubscribeUpdateIntervalService::class)->hours());
    }

    protected function loadConfig()
    {
        $content = subscribe_template('singbox');
        if ($content !== null && ($reason = SingBoxTemplate::invalidReason($content)) !== null) {
            Log::warning('Invalid subscription template; using built-in default', [
                'template' => 'singbox',
                'reason' => $reason,
            ]);
            $content = null;
        }

        // A saved null explicitly selects the built-in template.
        $decoded = json_decode($content ?? file_get_contents(base_path(self::DEFAULT_TEMPLATE_FILE)), true);
        // F-F-02-31: never propagate a null/invalid template into
        // buildOutbounds; fall back to the built-in default, then to an
        // empty-outbounds skeleton.
        if (!is_array($decoded) || !isset($decoded['outbounds']) || !is_array($decoded['outbounds'])) {
            Log::warning('SingBox template decoded without outbounds; falling back to built-in default');
            $decoded = json_decode((string) @file_get_contents(base_path(self::DEFAULT_TEMPLATE_FILE)), true);
            if (!is_array($decoded) || !isset($decoded['outbounds']) || !is_array($decoded['outbounds'])) {
                $decoded = is_array($decoded) ? $decoded : [];
                $decoded['outbounds'] = [];
            }
        }
        return $decoded;
    }

    protected function buildOutbounds()
    {
        $outbounds = $this->config['outbounds'] ?? [];
        $proxies = [];
        foreach ($this->servers as $item) {
            $protocol_settings = $item['protocol_settings'];
            // F-F-02-23: respect a node-level password override for every
            // protocol (previously only shadowsocks did); fall back to the
            // user uuid when the node carries no password of its own.
            $credential = !empty($item['password']) ? $item['password'] : $this->user['uuid'];
            if ($item['type'] === Server::TYPE_SHADOWSOCKS) {
                $ssConfig = $this->buildShadowsocks($item['password'], $item);
                $proxies[] = $ssConfig;
            }
            if ($item['type'] === Server::TYPE_TROJAN) {
                $trojanConfig = $this->buildTrojan($credential, $item);
                $proxies[] = $trojanConfig;
            }
            if ($item['type'] === Server::TYPE_VMESS) {
                $vmessConfig = $this->buildVmess($credential, $item);
                $proxies[] = $vmessConfig;
            }
            if (
                $item['type'] === Server::TYPE_VLESS
                // F-F-02-22: h2/xhttp are buildable by buildTransport and
                // must not be silently dropped by this whitelist.
                && in_array(data_get($protocol_settings, 'network'), ['tcp', 'ws', 'grpc', 'http', 'quic', 'httpupgrade', 'h2', 'xhttp'])
            ) {
                $vlessConfig = $this->buildVless($credential, $item);
                $proxies[] = $vlessConfig;
            }
            if ($item['type'] === Server::TYPE_HYSTERIA) {
                $hysteriaConfig = $this->buildHysteria($credential, $item);
                $proxies[] = $hysteriaConfig;
            }
            if ($item['type'] === Server::TYPE_TUIC) {
                $tuicConfig = $this->buildTuic($credential, $item);
                $proxies[] = $tuicConfig;
            }
            if ($item['type'] === Server::TYPE_ANYTLS) {
                $anytlsConfig = $this->buildAnyTLS($credential, $item);
                $proxies[] = $anytlsConfig;
            }
            if ($item['type'] === Server::TYPE_SOCKS) {
                $socksConfig = $this->buildSocks($credential, $item);
                $proxies[] = $socksConfig;
            }
            if ($item['type'] === Server::TYPE_HTTP) {
                $httpConfig = $this->buildHttp($credential, $item);
                $proxies[] = $httpConfig;
            }
        }
        foreach ($outbounds as &$outbound) {
            if (!in_array($outbound['type'], ['urltest', 'selector'])) {
                continue;
            }

            $include = $outbound['include'] ?? null;
            $exclude = $outbound['exclude'] ?? null;
            $fallback = $outbound['fallback'] ?? null;
            unset($outbound['include'], $outbound['exclude'], $outbound['fallback']);

            $allTags = array_column($proxies, 'tag');
            $tags = $allTags;

            if ($include !== null && $include !== '') {
                $tags = array_values(array_filter(
                    $tags,
                    fn($tag) => $this->matchesPattern($include, $tag)
                ));
            }

            if ($exclude !== null && $exclude !== '') {
                $tags = array_values(array_filter(
                    $tags,
                    fn($tag) => !$this->matchesPattern($exclude, $tag)
                ));
            }

            if (empty($tags) && $fallback !== null) {
                $tags = $this->resolveFallback($fallback, $allTags, $outbounds, $outbound['tag'] ?? '');
            }

            $outbound['outbounds'] ??= [];
            array_push($outbound['outbounds'], ...$tags);
        }
        unset($outbound);

        $outbounds = array_merge($outbounds, $proxies);

        // AI domain split (2026-12-24): when the subscription contains
        // clean-exit nodes (Taiwan/Singapore/US/UK), add a urltest group
        // from those nodes only; applyAiSplitRouteRules() then steers
        // the AI domains to it. With no clean-exit node the output is
        // unchanged. See App\Support\AiDomainSplit.
        $this->aiSplitTags = AiDomainSplit::cleanNames(array_column($proxies, 'tag'));
        if ($this->aiSplitTags !== []
            && !in_array(AiDomainSplit::GROUP_NAME, array_column($outbounds, 'tag'), true)) {
            $outbounds[] = [
                'type' => 'urltest',
                'tag' => AiDomainSplit::GROUP_NAME,
                'outbounds' => $this->aiSplitTags,
                'url' => 'http://www.gstatic.com/generate_204',
                'interval' => '5m',
                'tolerance' => 50,
            ];
        }

        $this->config['outbounds'] = $outbounds;
        return $outbounds;
    }

    /**
     * Insert the AI split route rules ahead of the generic template
     * rules (the geosite-cn / private-IP direct rules): the first rule
     * carrying a rule_set or ip_is_private marks the generic section.
     * In rule mode the clash_mode entries above do not match, so the
     * AI rules are the first effective ones; an explicit client global
     * mode still wins, as a manual override should.
     */
    private function applyAiSplitRouteRules(): void
    {
        if ($this->aiSplitTags === [] || !isset($this->config['route']['rules'])) {
            return;
        }

        $rules = $this->config['route']['rules'];
        $insertAt = count($rules);
        foreach ($rules as $i => $rule) {
            if (isset($rule['rule_set']) || isset($rule['ip_is_private'])) {
                $insertAt = $i;
                break;
            }
        }
        array_splice($rules, $insertAt, 0, AiDomainSplit::singBoxRules(AiDomainSplit::GROUP_NAME));
        $this->config['route']['rules'] = $rules;
    }

    /**
     * Subscription-domain DIRECT rule (batch-2 grouping plan R5):
     * the Clash family has always pinned the subscription host to
     * DIRECT so a client can always re-fetch its own subscription;
     * SingBox payloads never did, which this method closes.
     *
     * The host comes from the semantic trust layer
     * (Helper::trustedSubscribeDomain - registry ACTIVE names and
     * the admin subscribe_url list are trusted, anything else falls
     * back to the trusted subscribe URL's host, registry faults fail
     * open), then passes a Clash-style normalisation (port stripped,
     * lower-cased, DNS syntax re-checked) because the fail-open
     * branch returns the raw Host header and a port-bearing value
     * would never match a sing-box domain rule.
     *
     * Deliberately NOT gated on the AI split: subscriptions without
     * clean-exit nodes need the rule just as much. The rule is
     * spliced immediately ahead of the AI rules (same anchor - the
     * first rule_set / ip_is_private rule), mirroring the Clash
     * family's "only the DIRECT rule stays in front of the AI rules"
     * ordering. Templates without route rules or without a direct
     * outbound simply get no rule; generation never fails over this.
     */
    private function applySubscribeDomainDirectRule(): void
    {
        if (!isset($this->config['route']['rules']) || !is_array($this->config['route']['rules'])) {
            return;
        }
        $directTag = null;
        foreach ($this->config['outbounds'] ?? [] as $outbound) {
            if (($outbound['type'] ?? null) === 'direct') {
                $directTag = (string) ($outbound['tag'] ?? 'direct');
                break;
            }
        }
        if ($directTag === null) {
            Log::warning('SingBox template has no direct outbound; subscription-domain DIRECT rule skipped');
            return;
        }
        $token = $this->user['token'] ?? null;
        if (!is_string($token) || $token === '') {
            return;
        }
        try {
            $host = Helper::trustedSubscribeDomain(
                request()->header('Host'),
                Helper::getSubscribeUrl($token)
            );
        } catch (\Throwable $e) {
            Log::warning('SingBox subscription-domain resolution failed; DIRECT rule skipped', [
                'exception_type' => $e::class,
            ]);
            return;
        }
        $host = self::normalizeSubscribeDomain(is_string($host) ? $host : null);
        if ($host === null) {
            return;
        }

        $rules = $this->config['route']['rules'];
        $insertAt = count($rules);
        foreach ($rules as $i => $rule) {
            if (($rule['outbound'] ?? null) === AiDomainSplit::GROUP_NAME
                || isset($rule['rule_set']) || isset($rule['ip_is_private'])) {
                $insertAt = $i;
                break;
            }
        }
        array_splice($rules, $insertAt, 0, [['domain' => [$host], 'outbound' => $directTag]]);
        $this->config['route']['rules'] = $rules;
    }

    /**
     * Clash-style Host normalisation (see Clash::subscriptionDomain):
     * strip any port, lower-case, and require a plain DNS name, so a
     * crafted or port-bearing value can never become a rule that
     * silently never matches - or matches the wrong thing.
     */
    private static function normalizeSubscribeDomain(?string $host): ?string
    {
        if ($host === null) {
            return null;
        }
        $host = trim($host);
        if (str_contains($host, ':')) {
            $host = explode(':', $host, 2)[0];
        }
        $host = strtolower($host);
        if ($host === '' || strlen($host) > 253) {
            return null;
        }
        if (!preg_match('/^([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host)) {
            return null;
        }
        return $host;
    }

    /**
     * Safely match a user-supplied pattern against a node tag.
     *
     * Accepts either:
     *   - a bare pattern (e.g. "HK|香港") — wrapped with `~...~ui` delimiters
     *   - a fully-delimited pattern (e.g. "/foo/i", "#bar#u") — used as-is
     *
     * Uses `~` as the default delimiter (rare in node names) and escapes any
     * literal `~` in bare patterns. Invalid patterns never throw; they log a
     * warning and return false so the outbound simply stays empty rather than
     * breaking subscription generation.
     */
    protected function matchesPattern(string $pattern, string $subject): bool
    {
        // F-F-02-24: ReDoS guard — reject over-long patterns and nested
        // quantifiers (the classic catastrophic-backtracking shape)
        // before the pattern ever reaches preg_match.
        if (strlen($pattern) > 200 || preg_match('/\([^)]*[+*][^)]*\)\s*[+*]/', $pattern) === 1) {
            Log::warning('[SingBox] outbound pattern rejected by complexity guard', ['pattern' => $pattern]);
            return false;
        }
        static $cache = [];

        if (!isset($cache[$pattern])) {
            $trimmed = trim($pattern);
            $first = $trimmed !== '' ? $trimmed[0] : '';
            $looksDelimited = in_array($first, ['/', '#', '~', '@', '%'], true)
                && preg_match('/^(.)(.*)\1[a-zA-Z]*$/us', $trimmed) === 1;

            $cache[$pattern] = $looksDelimited
                ? $trimmed
                : '~' . str_replace('~', '\~', $pattern) . '~ui';
        }

        $compiled = $cache[$pattern];

        $result = @preg_match($compiled, $subject);

        if ($result === false) {
            $err = preg_last_error_msg();
            Log::warning("[SingBox] invalid outbound pattern {$pattern}: {$err}");
            $cache[$pattern] = '~(*FAIL)~';
            return false;
        }

        return $result === 1;
    }

    /**
     * Resolve a fallback value into a list of usable outbound tags.
     *
     * Accepted shapes (string or array, mixed freely):
     *   - "direct"                 → built-in outbound tag (direct/block/...)
     *   - "Singapore-03"           → exact node tag
     *   - "节点选择"                → another group's tag defined in template
     *   - "JP|日本"                → pattern matched against available node tags
     *   - ["HK-01", "JP-02"]       → list, each resolved in order, first hit wins
     *   - ["JP|日本", "direct"]    → pattern first, then hard fallback
     *
     * Returns the first non-empty resolution. Logs if nothing resolves.
     */
    protected function resolveFallback($fallback, array $allTags, array $outbounds, string $groupTag): array
    {
        $candidates = is_array($fallback) ? $fallback : [$fallback];
        $templateTags = array_column($outbounds, 'tag');

        foreach ($candidates as $candidate) {
            if (!is_string($candidate) || $candidate === '') {
                continue;
            }

            if (in_array($candidate, $allTags, true) || in_array($candidate, $templateTags, true)) {
                return [$candidate];
            }

            $matched = array_values(array_filter(
                $allTags,
                fn($tag) => $this->matchesPattern($candidate, $tag)
            ));

            if (!empty($matched)) {
                return $matched;
            }
        }

        Log::warning("[SingBox] outbound group '{$groupTag}' fallback unresolved; group left empty");
        return [];
    }

    /**
     * 根据客户端版本自适应配置格式
     * 模板基准格式: 现代格式 (DNS type 化 + 规则动作, 1.12.0+ 原生);
     * 旧版客户端按下方阶梯逐级降级
     */
    protected function adaptConfigForVersion(): void
    {
        $coreVersion = $this->getSingBoxCoreVersion();
        if (empty($coreVersion)) {
            // 无版本信息时下发基准现代形, 与 >= 1.12 同等处理
            $this->removeDnsServerDetourToEmptyDirectOutbound();
            return;
        }

        // >= 1.12.0: 移除已删除的 block/dns 出站
        // (1.12 起默认拒绝 legacy special outbounds, 1.13 正式移除)
        if (version_compare($coreVersion, '1.12.0', '>=')) {
            $this->upgradeSpecialOutboundsToActions();
            $this->removeDnsServerDetourToEmptyDirectOutbound();
        }

        // < 1.11.0: rule action 降级为旧出站; 恢复废弃字段
        if (version_compare($coreVersion, '1.11.0', '<')) {
            $this->downgradeActionsToSpecialOutbounds();
            $this->restoreDeprecatedInboundFields();
        }

        // < 1.12.0: DNS type+server → 旧 address 格式
        if (version_compare($coreVersion, '1.12.0', '<')) {
            $this->convertDnsServersToLegacy();
        }

        // < 1.10.0: tun address 数组 → inet4_address/inet6_address
        if (version_compare($coreVersion, '1.10.0', '<')) {
            $this->convertTunAddressToLegacy();
        }
    }

    /**
     * sing-box >= 1.12: typed DNS 服务器若 detour 到一个空 direct 出站,
     * 核心会直接拒绝启动 ("detour to an empty direct outbound makes no
     * sense"); 现代形里 typed 服务器默认即直连拨号, 该 detour 是冗余的,
     * 必须省略。旧格式 (< 1.12) 的拨号默认走默认出站, detour 在彼处是
     * 承重的 (去掉会造成 DNS 查询回环), 故此处仅对现代形生效, 旧格式
     * 转换路径原样保留 detour。
     */
    private function removeDnsServerDetourToEmptyDirectOutbound(): void
    {
        if (!isset($this->config['dns']['servers']) || !isset($this->config['outbounds'])) {
            return;
        }
        $emptyDirectTags = [];
        foreach ($this->config['outbounds'] as $outbound) {
            if (($outbound['type'] ?? null) === 'direct'
                && count(array_diff(array_keys($outbound), ['type', 'tag'])) === 0) {
                $emptyDirectTags[] = $outbound['tag'] ?? null;
            }
        }
        if ($emptyDirectTags === []) {
            return;
        }
        foreach ($this->config['dns']['servers'] as &$server) {
            if (isset($server['detour']) && in_array($server['detour'], $emptyDirectTags, true)) {
                unset($server['detour']);
            }
        }
        unset($server);
    }

    /**
     * 获取核心版本 (Hiddify/SFM 等映射到内核版本)
     */
    private function getSingBoxCoreVersion(): ?string
    {
        // 优先从 UA 提取核心版本
        if (!empty($this->userAgent)) {
            if (preg_match('/sing-box\s+v?(\d+(?:\.\d+){0,2})/i', $this->userAgent, $matches)) {
                return $matches[1];
            }
        }

        if (empty($this->clientVersion)) {
            return null;
        }

        if ($this->clientName === 'sing-box') {
            return $this->clientVersion;
        }

        // F-F-02-25: non-sing-box clients (hiddify/sfm/...) must not be
        // assumed to run the newest core. Use a conservative floor whose
        // format every supported client generation can parse; the legacy
        // downgrade ladder in adaptConfigForVersion handles the rest.
        return '1.11.0';
    }

    /**
     * sing-box >= 1.12.0: block/dns 出站升级为 action
     * (1.12 起默认拒绝 legacy special outbounds, 1.13 正式移除,
     * 故自 1.12.0 起即执行升级, 与调用处阶梯一致)
     */
    private function upgradeSpecialOutboundsToActions(): void
    {
        $removedTags = [];
        $this->config['outbounds'] = array_values(array_filter(
            $this->config['outbounds'] ?? [],
            function ($outbound) use (&$removedTags) {
                if (in_array($outbound['type'] ?? '', ['block', 'dns'])) {
                    $removedTags[$outbound['tag']] = $outbound['type'];
                    return false;
                }
                return true;
            }
        ));

        if (empty($removedTags)) {
            return;
        }

        if (isset($this->config['route']['rules'])) {
            foreach ($this->config['route']['rules'] as &$rule) {
                if (!isset($rule['outbound']) || !isset($removedTags[$rule['outbound']])) {
                    continue;
                }
                $type = $removedTags[$rule['outbound']];
                unset($rule['outbound']);
                $rule['action'] = $type === 'dns' ? 'hijack-dns' : 'reject';
            }
            unset($rule);
        }
    }

    /**
     * sing-box < 1.11.0: rule action 降级为旧 block/dns 出站
     */
    private function downgradeActionsToSpecialOutbounds(): void
    {
        $needsDnsOutbound = false;
        $needsBlockOutbound = false;

        if (isset($this->config['route']['rules'])) {
            // sniff/resolve 规则动作在 1.11 才引入, 旧版删除;
            // 其行为由 restoreDeprecatedInboundFields() 还原为入站字段
            $this->config['route']['rules'] = array_values(array_filter(
                $this->config['route']['rules'],
                fn($rule) => !in_array($rule['action'] ?? '', ['sniff', 'resolve'], true)
            ));

            foreach ($this->config['route']['rules'] as &$rule) {
                if (!isset($rule['action'])) {
                    continue;
                }
                switch ($rule['action']) {
                    case 'hijack-dns':
                        unset($rule['action']);
                        $rule['outbound'] = 'dns-out';
                        $needsDnsOutbound = true;
                        break;
                    case 'reject':
                        unset($rule['action']);
                        $rule['outbound'] = 'block';
                        $needsBlockOutbound = true;
                        break;
                }
            }
            unset($rule);
        }

        if ($needsBlockOutbound) {
            $this->config['outbounds'][] = ['type' => 'block', 'tag' => 'block'];
        }
        if ($needsDnsOutbound) {
            $this->config['outbounds'][] = ['type' => 'dns', 'tag' => 'dns-out'];
        }
    }

    /**
     * sing-box < 1.11.0: 恢复废弃的入站字段
     */
    private function restoreDeprecatedInboundFields(): void
    {
        if (!isset($this->config['inbounds'])) {
            return;
        }
        foreach ($this->config['inbounds'] as &$inbound) {
            if ($inbound['type'] === 'tun') {
                $inbound['endpoint_independent_nat'] = true;
            }
            // 模板基准 (1.11+) 把 sniff/domain_strategy 放在 route 规则动作里;
            // 旧版没有规则动作, 还原为入站字段 (与旧模板行为一致)
            $inbound['sniff'] = true;
            $inbound['sniff_override_destination'] = true;
            $inbound['domain_strategy'] = 'prefer_ipv4';
        }
    }

    /**
     * sing-box < 1.12.0: 将新 DNS server type+server 格式转换为旧 address 格式;
     * 同时把 route.default_domain_resolver 还原为旧版 outbound DNS 规则
     */
    private function convertDnsServersToLegacy(): void
    {
        if (isset($this->config['dns']['servers'])) {
            foreach ($this->config['dns']['servers'] as &$server) {
                if (!isset($server['type'])) {
                    continue;
                }
                $type = $server['type'];
                $host = $server['server'] ?? null;
                if (isset($server['server_port'])) {
                    $host .= ':' . $server['server_port'];
                }
                switch ($type) {
                    case 'https':
                        $server['address'] = "https://{$host}" . ($server['path'] ?? '/dns-query');
                        break;
                    case 'h3':
                        $server['address'] = "h3://{$host}" . ($server['path'] ?? '/dns-query');
                        break;
                    case 'tls':
                        $server['address'] = "tls://{$host}";
                        break;
                    case 'tcp':
                        $server['address'] = "tcp://{$host}";
                        break;
                    case 'quic':
                        $server['address'] = "quic://{$host}";
                        break;
                    case 'local':
                        $server['address'] = 'local';
                        break;
                    case 'fakeip':
                        $server['address'] = 'fakeip';
                        $fakeip = ['enabled' => true];
                        foreach (['inet4_range', 'inet6_range'] as $rangeKey) {
                            if (isset($server[$rangeKey])) {
                                $fakeip[$rangeKey] = $server[$rangeKey];
                                unset($server[$rangeKey]);
                            }
                        }
                        $this->config['dns']['fakeip'] = $fakeip;
                        break;
                    case 'dhcp':
                        $server['address'] = 'dhcp://' . ($server['interface'] ?? 'auto');
                        unset($server['interface']);
                        break;
                    case 'block':
                        $server['address'] = 'rcode://refused';
                        break;
                    case 'rcode':
                        $server['address'] = 'rcode://' . ($server['rcode'] ?? 'success');
                        unset($server['rcode']);
                        break;
                    default:
                        $server['address'] = $host;
                        break;
                }
                if (isset($server['domain_resolver'])) {
                    $resolver = $server['domain_resolver'];
                    $server['address_resolver'] = is_array($resolver) ? ($resolver['server'] ?? null) : $resolver;
                }
                unset($server['type'], $server['server'], $server['server_port'], $server['path'], $server['domain_resolver']);
            }
            unset($server);
        }

        // route.default_domain_resolver (1.12+) -> 旧版 outbound DNS 规则 (出站自身域名解析)
        $resolver = $this->config['route']['default_domain_resolver'] ?? null;
        if ($resolver !== null) {
            unset($this->config['route']['default_domain_resolver']);
            $tag = is_array($resolver) ? ($resolver['server'] ?? null) : $resolver;
            if (is_string($tag) && $tag !== '') {
                $rules = $this->config['dns']['rules'] ?? [];
                array_unshift($rules, ['outbound' => ['any'], 'server' => $tag]);
                $this->config['dns']['rules'] = $rules;
            }
        }
    }

    /**
     * sing-box < 1.10.0: 将 tun address 数组转换为 inet4_address/inet6_address
     */
    private function convertTunAddressToLegacy(): void
    {
        if (!isset($this->config['inbounds'])) {
            return;
        }
        foreach ($this->config['inbounds'] as &$inbound) {
            if ($inbound['type'] !== 'tun' || !isset($inbound['address'])) {
                continue;
            }
            foreach ($inbound['address'] as $addr) {
                if (str_contains($addr, ':')) {
                    $inbound['inet6_address'] = $addr;
                } else {
                    $inbound['inet4_address'] = $addr;
                }
            }
            unset($inbound['address']);
        }
    }

    protected function buildShadowsocks($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings');
        $array = [];
        $array['tag'] = $server['name'];
        $array['type'] = 'shadowsocks';
        $array['server'] = $server['host'];
        $array['server_port'] = $server['port'];
        $array['method'] = data_get($protocol_settings, 'cipher');
        $array['password'] = data_get($server, 'password', $password);
        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $array['plugin'] = data_get($protocol_settings, 'plugin');
            $array['plugin_opts'] = data_get($protocol_settings, 'plugin_opts', '');
        }

        return $array;
    }


    protected function buildVmess($uuid, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [
            'tag' => $server['name'],
            'type' => 'vmess',
            'server' => $server['host'],
            'server_port' => $server['port'],
            'uuid' => $uuid,
            'security' => 'auto',
            'alter_id' => 0,
        ];

        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls_settings.allow_insecure'),
            ];

            $this->appendUtls($array['tls'], $protocol_settings);
            $this->appendEch($array['tls'], data_get($protocol_settings, 'tls_settings.ech'));

            if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                $array['tls']['server_name'] = $serverName;
            }
        }

        $this->appendMultiplex($array, $protocol_settings);

        if ($transport = $this->buildTransport($protocol_settings, $server)) {
            $array['transport'] = $transport;
        }
        return $array;
    }

    protected function buildVless($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            "type" => "vless",
            "tag" => $server['name'],
            "server" => $server['host'],
            "server_port" => $server['port'],
            "uuid" => $password,
            "packet_encoding" => data_get($server, "suzu_udp_enabled", true) ? "xudp" : null,
        ];
        if ($flow = data_get($protocol_settings, 'flow')) {
            $array['flow'] = $flow;
        }

        if (data_get($protocol_settings, 'tls')) {
            $tlsMode = (int) data_get($protocol_settings, 'tls', 0);
            $tlsConfig = [
                'enabled' => true,
                'insecure' => $tlsMode === 2
                    ? (bool) data_get($protocol_settings, 'reality_settings.allow_insecure', false)
                    : (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false),
            ];

            $this->appendUtls($tlsConfig, $protocol_settings);

            switch ($tlsMode) {
                case 1:
                    $this->appendEch($tlsConfig, data_get($protocol_settings, 'tls_settings.ech'));
                    if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                        $tlsConfig['server_name'] = $serverName;
                    }
                    break;
                case 2:
                    $tlsConfig['server_name'] = data_get($protocol_settings, 'reality_settings.server_name');
                    $tlsConfig['reality'] = [
                        'enabled' => true,
                        'public_key' => data_get($protocol_settings, 'reality_settings.public_key'),
                        'short_id' => data_get($protocol_settings, 'reality_settings.short_id')
                    ];
                    break;
            }

            $array['tls'] = $tlsConfig;
        }

        $this->appendMultiplex($array, $protocol_settings);

        if ($transport = $this->buildTransport($protocol_settings, $server)) {
            $array['transport'] = $transport;
        }

        return array_filter($array, fn($v) => !is_null($v));
    }

    protected function buildTrojan($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [
            'tag' => $server['name'],
            'type' => 'trojan',
            'server' => $server['host'],
            'server_port' => $server['port'],
            'password' => $password,
        ];

        $tlsMode = (int) data_get($protocol_settings, 'tls', 1);
        $tlsConfig = ['enabled' => true];

        switch ($tlsMode) {
            case 2: // Reality
                $tlsConfig['insecure'] = (bool) data_get($protocol_settings, 'reality_settings.allow_insecure', false);
                $tlsConfig['server_name'] = data_get($protocol_settings, 'reality_settings.server_name');
                $tlsConfig['reality'] = [
                    'enabled' => true,
                    'public_key' => data_get($protocol_settings, 'reality_settings.public_key'),
                    'short_id' => data_get($protocol_settings, 'reality_settings.short_id'),
                ];
                break;
            default: // Standard TLS
                $tlsConfig['insecure'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
                $this->appendEch($tlsConfig, data_get($protocol_settings, 'tls_settings.ech'));
                if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                    $tlsConfig['server_name'] = $serverName;
                }
                break;
        }

        $this->appendUtls($tlsConfig, $protocol_settings);
        $array['tls'] = $tlsConfig;

        $this->appendMultiplex($array, $protocol_settings);

        if ($transport = $this->buildTransport($protocol_settings, $server)) {
            $array['transport'] = $transport;
        }
        return $array;
    }

    protected function buildHysteria($password, $server): array
    {
        $protocol_settings = $server['protocol_settings'];
        $baseConfig = [
            'server' => $server['host'],
            'server_port' => $server['port'],
            'tag' => $server['name'],
            'tls' => [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls.allow_insecure', false),
            ]
        ];
        // 支持 1.11.0 版本及以上 `server_ports` 和 `hop_interval` 配置
        if ($this->supportsFeature('sing-box', '1.11.0')) {
            if (isset($server['ports'])) {
                $baseConfig['server_ports'] = [str_replace('-', ':', $server['ports'])];
            }
            if (isset($protocol_settings['hop_interval'])) {
                $baseConfig['hop_interval'] = "{$protocol_settings['hop_interval']}s";
            }
        }

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $baseConfig['tls']['server_name'] = $serverName;
        }
        $this->appendEch($baseConfig['tls'], data_get($protocol_settings, 'tls.ech'));
        $speedConfig = [
            'up_mbps' => data_get($protocol_settings, 'bandwidth.up'),
            'down_mbps' => data_get($protocol_settings, 'bandwidth.down'),
        ];
        $versionConfig = match ((int) data_get($protocol_settings, 'version', 1)) {
            2 => [
                'type' => 'hysteria2',
                'password' => $password,
                'obfs' => data_get($protocol_settings, 'obfs.open') ? [
                    'type' => data_get($protocol_settings, 'obfs.type'),
                    'password' => data_get($protocol_settings, 'obfs.password')
                ] : null,
            ],
            default => [
                'type' => 'hysteria',
                'auth_str' => $password,
                'obfs' => data_get($protocol_settings, 'obfs.password'),
                'disable_mtu_discovery' => true,
            ]
        };

        return array_filter(
            array_merge($baseConfig, $speedConfig, $versionConfig),
            fn($v) => !is_null($v)
        );
    }

    protected function buildTuic($password, $server): array
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'type' => 'tuic',
            'tag' => $server['name'],
            'server' => $server['host'],
            'server_port' => $server['port'],
            'congestion_control' => data_get($protocol_settings, 'congestion_control', 'cubic'),
            'udp_relay_mode' => data_get($protocol_settings, 'udp_relay_mode', 'native'),
            'zero_rtt_handshake' => true,
            'heartbeat' => '10s',
            'tls' => [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls.allow_insecure', false),
                'alpn' => data_get($protocol_settings, 'alpn', ['h3']),
            ]
        ];

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $array['tls']['server_name'] = $serverName;
        }
        $this->appendEch($array['tls'], data_get($protocol_settings, 'tls.ech'));

        if ((int) data_get($protocol_settings, 'version') === 4) {
            $array['token'] = $password;
        } else {
            $array['uuid'] = $password;
            $array['password'] = $password;
        }

        return $array;
    }

    protected function buildAnyTLS($password, $server): array
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'type' => 'anytls',
            'tag' => $server['name'],
            'server' => $server['host'],
            'password' => $password,
            'server_port' => $server['port'],
            'tls' => [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls.allow_insecure', false),
                'alpn' => data_get($protocol_settings, 'alpn', ['h3']),
            ]
        ];

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $array['tls']['server_name'] = $serverName;
        }
        $this->appendEch($array['tls'], data_get($protocol_settings, 'tls.ech'));

        return $array;
    }

    protected function buildSocks($password, $server): array
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'type' => 'socks',
            'tag' => $server['name'],
            'server' => $server['host'],
            'server_port' => $server['port'],
            'version' => '5', // 默认使用 socks5
            'username' => $password,
            'password' => $password,
        ];

        if (data_get($protocol_settings, 'udp_over_tcp')) {
            $array['udp_over_tcp'] = true;
        }

        return $array;
    }

    protected function buildHttp($password, $server): array
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'type' => 'http',
            'tag' => $server['name'],
            'server' => $server['host'],
            'server_port' => $server['port'],
            'username' => $password,
            'password' => $password,
        ];

        if ($path = data_get($protocol_settings, 'path')) {
            $array['path'] = $path;
        }

        if ($headers = data_get($protocol_settings, 'headers')) {
            $array['headers'] = $headers;
        }

        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false),
            ];

            if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                $array['tls']['server_name'] = $serverName;
            }
            $this->appendEch($array['tls'], data_get($protocol_settings, 'tls_settings.ech'));
        }

        return $array;
    }

    protected function buildTransport(array $protocol_settings, array $server): ?array
    {
        $transport = match (data_get($protocol_settings, 'network')) {
            'tcp' => data_get($protocol_settings, 'network_settings.header.type') === 'http' ? [
                'type' => 'http',
                'path' => Arr::random(data_get($protocol_settings, 'network_settings.header.request.path', ['/'])),
                'host' => data_get($protocol_settings, 'network_settings.header.request.headers.Host', [])
            ] : null,
            'ws' => [
                'type' => 'ws',
                'path' => data_get($protocol_settings, 'network_settings.path'),
                'headers' => ($host = data_get($protocol_settings, 'network_settings.headers.Host')) ? ['Host' => $host] : null,
                'max_early_data' => 0,
            ],
            'grpc' => [
                'type' => 'grpc',
                'service_name' => data_get($protocol_settings, 'network_settings.serviceName')
            ],
            'h2' => [
                'type' => 'http',
                'host' => data_get($protocol_settings, 'network_settings.host'),
                'path' => data_get($protocol_settings, 'network_settings.path')
            ],
            'httpupgrade' => [
                'type' => 'httpupgrade',
                'path' => data_get($protocol_settings, 'network_settings.path'),
                'host' => data_get($protocol_settings, 'network_settings.host', $server['host']),
                'headers' => data_get($protocol_settings, 'network_settings.headers')
            ],
            'xhttp' => [
                'type' => 'xhttp',
                'path' => data_get($protocol_settings, 'network_settings.path'),
                'host' => data_get($protocol_settings, 'network_settings.host', $server['host']),
                'mode' => data_get($protocol_settings, 'network_settings.mode', 'auto')
            ],
            'quic' => ['type' => 'quic'],
            default => null
        };

        if (!$transport) {
            return null;
        }

        return array_filter($transport, fn($v) => !is_null($v));
    }

    protected function appendMultiplex(&$array, $protocol_settings)
    {
        if ($multiplex = data_get($protocol_settings, 'multiplex')) {
            if (data_get($multiplex, 'enabled')) {
                $array['multiplex'] = [
                    'enabled' => true,
                    'protocol' => data_get($multiplex, 'protocol', 'yamux'),
                    'max_connections' => data_get($multiplex, 'max_connections'),
                    'min_streams' => data_get($multiplex, 'min_streams'),
                    'max_streams' => data_get($multiplex, 'max_streams'),
                    'padding' => (bool) data_get($multiplex, 'padding', false),
                ];
                if (data_get($multiplex, 'brutal.enabled')) {
                    $array['multiplex']['brutal'] = [
                        'enabled' => true,
                        'up_mbps' => data_get($multiplex, 'brutal.up_mbps'),
                        'down_mbps' => data_get($multiplex, 'brutal.down_mbps'),
                    ];
                }
                $array['multiplex'] = array_filter($array['multiplex'], fn($v) => !is_null($v));
            }
        }
    }

    protected function appendUtls(&$tlsConfig, $protocol_settings)
    {
        if ($utls = data_get($protocol_settings, 'utls')) {
            if (data_get($utls, 'enabled')) {
                $tlsConfig['utls'] = [
                    'enabled' => true,
                    'fingerprint' => Helper::getTlsFingerprint($utls)
                ];
            }
        }
    }

    protected function appendEch(&$tlsConfig, $ech): void
    {
        if ($normalized = Helper::normalizeEchSettings($ech)) {
            // Client outbound only needs the public ECH config, not the server's private key
            $tlsConfig['ech'] = array_filter([
                'enabled' => true,
                'config' => data_get($normalized, 'config') ? [data_get($normalized, 'config')] : null,
                'query_server_name' => data_get($normalized, 'query_server_name'),
            ], fn($value) => $value !== null);
        }
    }
}
