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
 * The split is injected by the Clash / ClashMeta / SingBox builders
 * only when at least one clean-exit node is present in the
 * subscription; otherwise the generated config is byte-identical to
 * the pre-split output.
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
    ];

    /**
     * Domain suffixes (the domain itself plus all subdomains).
     * api.openai.com is covered by openai.com and api.anthropic.com by
     * anthropic.com; both were in the requested set and are subsumed
     * here rather than listed twice.
     */
    public const SUFFIX_DOMAINS = [
        'openai.com',
        'anthropic.com',
        'chatgpt.com',
        'claude.ai',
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
}
