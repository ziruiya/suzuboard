<?php

namespace App\Support;

/**
 * AI-domain split routing (2026-12-24).
 *
 * Why: the Japan landing exits (23.175.24.28 / .117) are dirty records in
 * Google's geo database (Google Search geo-redirects them to Hong Kong),
 * so users on Japan lines get rejected by Gemini after login even though
 * the lines themselves work. Until the Japan exits are replaced, AI
 * service domains are steered to a dedicated group built only from
 * exits whose geo records are clean (Taiwan / Singapore / US / UK).
 * Japan and Hong Kong exits are deliberately excluded: Japan is the
 * dirty-geo problem being bypassed, and Hong Kong is region-blocked by
 * ChatGPT/Claude (API 403 unsupported_country) even though Gemini
 * itself allows it.
 *
 * Evidence: hidden_files/ai-reach-20261224/google-geo-report.md
 *
 * The split is injected by the Clash / ClashMeta / SingBox / Stash /
 * Surge / Surfboard builders only when at least one clean-exit node
 * is present in the subscription; otherwise the generated config is
 * byte-identical to the pre-split output. The remaining formats
 * (Shadowrocket, QuantumultX, Loon, General, Shadowsocks) carry node
 * lists only — they have no rule channel, so no server-side split can
 * reach them (see hidden_files/ai-split-20261224/app-fix-report.md).
 */
class AiDomainSplit
{
    /** Proxy-group / outbound tag name used by every builder. */
    public const GROUP_NAME = 'AI分流';

    /**
     * Node-name keywords that mark a clean exit. Node names follow the
     * fleet naming scheme ("A-台湾1", "VIP-美国2", "A-台湾1·IPv6", ...),
     * so a positive keyword match on the name is the discriminator the
     * builders already have. Exits not in this list (日本, 香港, ...)
     * never join the AI group.
     */
    private const CLEAN_NAME_KEYWORDS = ['台湾', '新加坡', '美国', '英国'];

    /**
     * Exact hosts (no subdomain matching beyond the host itself).
     * The googleapis.com entries are only the precise subdomains the
     * Gemini app talks to — the whole *.googleapis.com suffix is
     * intentionally NOT included.
     */
    public const EXACT_DOMAINS = [
        'gemini.google.com',
        'aistudio.google.com',
        'generativelanguage.googleapis.com',
        'oauthaccountmanager.googleapis.com',
        'signaler-pa.googleapis.com',
        'robinfrontend-pa.googleapis.com',
        'notifications-pa.googleapis.com',
        'growth-pa.googleapis.com',
        // Gemini web/app frontend sandbox API; listed in the Gemini
        // section of SukkaW's maintained AIGC ruleset (ai.conf).
        'aisandbox-pa.googleapis.com',
    ];

    /**
     * Domain suffixes (the domain itself plus all subdomains).
     * api.openai.com is covered by openai.com and api.anthropic.com by
     * anthropic.com; both were in the requested set and are subsumed
     * here rather than listed twice.
     *
     * The Gemini additions (2026-12-24, app follow-up) are the hosts
     * the Gemini apps call beyond the web set above; each is carried
     * by every major maintained ruleset's Gemini section (SukkaW
     * ai.conf, blackmatrix7 Gemini list, Loyalsoldier/v2fly
     * category-ai): bard.google.com is the legacy Gemini host still
     * used by app/web flows, proactivebackend-pa.googleapis.com is
     * the Assistant/Gemini app backend, geller-pa.googleapis.com is
     * the Gemini frontend ("Geller") backend, and gemini.google is
     * Google's Gemini product domain. The *.googleapis.com suffix as
     * a whole stays excluded on purpose.
     */
    public const SUFFIX_DOMAINS = [
        'openai.com',
        'anthropic.com',
        'chatgpt.com',
        'claude.ai',
        'bard.google.com',
        'proactivebackend-pa.googleapis.com',
        'geller-pa.googleapis.com',
        'gemini.google',
    ];

    /**
     * Filter node names down to the clean-exit ones, preserving order.
     *
     * @param  array<int, string>  $names
     * @return array<int, string>
     */
    public static function cleanNames(array $names): array
    {
        return array_values(array_filter($names, static function ($name) {
            if (!is_string($name) || $name === '') {
                return false;
            }
            foreach (self::CLEAN_NAME_KEYWORDS as $keyword) {
                if (str_contains($name, $keyword)) {
                    return true;
                }
            }
            return false;
        }));
    }

    /**
     * Clash-family rule lines steering the AI domains to $group.
     *
     * @return array<int, string>
     */
    public static function clashRules(string $group): array
    {
        $rules = [];
        foreach (self::EXACT_DOMAINS as $domain) {
            $rules[] = "DOMAIN,{$domain},{$group}";
        }
        foreach (self::SUFFIX_DOMAINS as $domain) {
            $rules[] = "DOMAIN-SUFFIX,{$domain},{$group}";
        }
        return $rules;
    }

    /**
     * Sing-box route rules steering the AI domains to $group.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function singBoxRules(string $group): array
    {
        return [
            ['domain' => self::EXACT_DOMAINS, 'outbound' => $group],
            ['domain_suffix' => self::SUFFIX_DOMAINS, 'outbound' => $group],
        ];
    }

    /**
     * Surge-family rule lines. Surge and Surfboard share the Clash
     * rule-line syntax ("DOMAIN,host,policy" /
     * "DOMAIN-SUFFIX,suffix,policy"), so the lines are identical.
     *
     * @return array<int, string>
     */
    public static function surgeRules(string $group): array
    {
        return self::clashRules($group);
    }

    /**
     * Inject the split into a Surge-family text config (Surge /
     * Surfboard): a url-test group line naming only the clean exits
     * is appended to the [Proxy Group] section, and the AI rules are
     * inserted at the head of the [Rule] section — right after the
     * subscribe-domain DIRECT rule when it leads the section, so they
     * win over the template's generic rules (e.g. the google keyword
     * rule that would otherwise send Gemini to the general group).
     *
     * Fail-safe by construction: with no clean node, or when either
     * section anchor is missing (e.g. a heavily customised template),
     * the config is returned byte-identical.
     *
     * @param  array<int, string>  $names  node names in the subscription
     */
    public static function injectTextConfig(string $config, array $names): string
    {
        $clean = self::cleanNames($names);
        if ($clean === []) {
            return $config;
        }

        // Stored templates may mix line endings (the DB-backed surge
        // template contains CRLF in places), so split on any ending.
        // When injecting, lines are rejoined with the first ending
        // found in the file; the no-injection paths above and below
        // return the input byte-identical.
        $eol = "\n";
        if (preg_match('/\r\n|\r|\n/', $config, $m)) {
            $eol = $m[0];
        }
        $lines = preg_split('/\r\n|\r|\n/', $config);

        $groupStart = null;
        $ruleStart = null;
        foreach ($lines as $i => $line) {
            $trimmed = trim($line);
            if ($trimmed === '[Proxy Group]') {
                $groupStart = $i;
            }
            if ($trimmed === '[Rule]') {
                $ruleStart = $i;
                break;
            }
        }
        if ($groupStart === null || $ruleStart === null || $ruleStart < $groupStart) {
            return $config;
        }

        // Group: append at the end of the [Proxy Group] section
        // unless a group with our name is already defined there.
        $hasGroup = false;
        for ($i = $groupStart + 1; $i < $ruleStart; $i++) {
            if (preg_match('/^\s*' . preg_quote(self::GROUP_NAME, '/') . '\s*=/', $lines[$i])) {
                $hasGroup = true;
                break;
            }
        }
        if (!$hasGroup) {
            $insertAt = $groupStart + 1;
            for ($i = $groupStart + 1; $i < $ruleStart; $i++) {
                if (trim($lines[$i]) !== '') {
                    $insertAt = $i + 1;
                }
            }
            $groupLine = self::GROUP_NAME . ' = url-test, ' . implode(', ', $clean)
                . ', url=http://www.gstatic.com/generate_204, interval=300';
            array_splice($lines, $insertAt, 0, [$groupLine]);
            $ruleStart++;
        }

        // Rules: land immediately after the leading subscribe-domain
        // DIRECT rule when present, otherwise ahead of the first real
        // rule of the section. Comments and blank lines are skipped.
        $insertAt = null;
        $scanLimit = min(count($lines), $ruleStart + 24);
        for ($i = $ruleStart + 1; $i < $scanLimit; $i++) {
            $trimmed = trim($lines[$i]);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $insertAt = preg_match('/^DOMAIN,[^,]+,DIRECT\s*$/', $trimmed) ? $i + 1 : $i;
            break;
        }
        array_splice($lines, $insertAt ?? $ruleStart + 1, 0, self::surgeRules(self::GROUP_NAME));

        return implode($eol, $lines);
    }
}
