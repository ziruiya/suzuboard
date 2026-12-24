<?php

/*
|--------------------------------------------------------------------------
| Suzu Endpoint Recovery (SB-Endpoint-01)
|--------------------------------------------------------------------------
|
| Server-side configuration for the endpoint contract registry, origin
| preflight probes and DNS cutover. Secrets (the Cloudflare API token)
| come from the server environment only: never store them in the
| database, never expose them to the admin frontend.
|
*/

return [
    'cloudflare' => [
        // Token with Zone.DNS Edit on the panel zones.
        // Set SUZU_CF_API_TOKEN in the panel .env. There is deliberately
        // no fallback to the generic CLOUDFLARE_API_TOKEN: <redacted>
        // a separate, broader credential and must not silently widen its
        // usage surface into the endpoint/DNS-cutover features here.
        'api_token' => env('SUZU_CF_API_TOKEN'),
        // DA-19: the two enterprise DNS services
        // (CloudflareEnterpriseDnsService, EnterpriseRelayDnsService)
        // read the token / zone id through these config keys, never
        // via env() at runtime (env() returns null outside config
        // files once config:cache has run). Deliberately NO fallback
        // to the generic CLOUDFLARE_API_TOKEN here: those services
        // have only ever accepted SUZU_CF_API_TOKEN / SUZU_CF_ZONE_ID,
        // and widening that scope is a separate finding (F-C-02-17),
        // not part of this fix.
        'enterprise_api_token' => env('SUZU_CF_API_TOKEN'),
        'enterprise_zone_id' => env('SUZU_CF_ZONE_ID'),
        'base_url' => env('SUZU_CF_API_BASE', 'https://api.cloudflare.com/client/v4'),
        'timeout' => (int) env('SUZU_CF_API_TIMEOUT', 15),

        // D-P1-03: per-node DNS-01 tokens. New nodes no longer clone
        // the fleet's shared Cloudflare credential; the panel mints
        // a token per node, scoped to that node's zone (DNS Write),
        // named after the node and revocable on its own. The minter
        // credential needs API Tokens:Edit on the account and lives
        // ONLY in the panel environment — it is never written into
        // a node config. Minting stays off until ops sets all three
        // values; while off (or on any API failure) new DNS nodes
        // are issued without dns_env and stay undeliverable until
        // seeded, exactly as before the SB-ER-010 clone existed.
        'node_token' => [
            'minting_enabled' => (bool) env('SUZU_CF_NODE_TOKEN_MINTING', false),
            'minter_token' => env('SUZU_CF_MINTER_TOKEN'),
            'account_id' => env('SUZU_CF_ACCOUNT_ID'),
            'name_prefix' => env('SUZU_CF_NODE_TOKEN_PREFIX', 'node-'),
            // Fallback zones for nodes whose domain is not yet
            // zone-resolvable (machine provisioning passes the public
            // IP as a placeholder): a token minted for such a node is
            // scoped to these zones instead of the node's own zone.
            'zones' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('SUZU_CF_NODE_TOKEN_ZONES', ''))
            ))),
        ],

        // BF-B: panel-central issuance for NEW nodes. When enabled,
        // a new node's cert_config carries no DNS-01 credential at
        // all (no dns_env, no per-node token): the panel issues the
        // certificate itself via ACME DNS-01 — using the panel-only
        // api_token above to present the challenge — and delivers
        // cert+key to the node as cert_mode=content over the
        // existing node-config channel. Renewal is driven by the
        // certs:central-maintain command. The ACME account key is
        // generated once and kept on the panel at account_key_path
        // (default storage/app/acme/), never in a node
        // config. Existing nodes are unaffected either way; while
        // disabled, new nodes keep the legacy D-P1-03 flow.
        'central_cert' => [
            'enabled' => (bool) env('SUZU_CF_CENTRAL_CERT', false),
            'acme_directory' => env('SUZU_ACME_DIRECTORY_URL', 'https://acme-v02.api.letsencrypt.org/directory'),
            'account_key_path' => env('SUZU_ACME_ACCOUNT_KEY_PATH'),
            'renew_before_days' => (int) env('SUZU_CENTRAL_CERT_RENEW_BEFORE_DAYS', 30),
            'propagation_poll_seconds' => (int) env('SUZU_CENTRAL_CERT_PROPAGATION_POLL', 5),
            'propagation_timeout_seconds' => (int) env('SUZU_CENTRAL_CERT_PROPAGATION_TIMEOUT', 120),
            // F-BFB-3 phase B: after the API readback, the TXT must
            // also be served by ALL of these public DoH sources
            // before the challenge is answered (anycast converges
            // unevenly; the API view alone proved insufficient).
            'public_doh_endpoints' => [
                'https://cloudflare-dns.com/dns-query',
                'https://dns.google/resolve',
            ],
            'public_poll_initial_seconds' => (int) env('SUZU_CENTRAL_CERT_PUBLIC_POLL_INITIAL', 2),
            'public_poll_max_seconds' => (int) env('SUZU_CENTRAL_CERT_PUBLIC_POLL_MAX', 10),
            'public_timeout_seconds' => (int) env('SUZU_CENTRAL_CERT_PUBLIC_TIMEOUT', 180),
            'public_request_timeout_seconds' => (int) env('SUZU_CENTRAL_CERT_PUBLIC_REQUEST_TIMEOUT', 10),
            'poll_attempts' => (int) env('SUZU_ACME_POLL_ATTEMPTS', 30),
            'poll_interval_seconds' => (int) env('SUZU_ACME_POLL_INTERVAL', 2),
        ],
    ],

    'cutover' => [
        // F-P-08-28: maximum age (seconds) of a passed preflight that
        // may still authorise a DNS cutover.
        'preflight_max_age_seconds' => (int) env('SUZU_ENDPOINT_PREFLIGHT_MAX_AGE', 3600),
    ],

    'probe' => [
        // Panel user whose uuid is borrowed at runtime as the probe
        // credential (patrol account). The uuid itself is never written
        // to the contract tables. The account id is deployment-specific
        // operational data: it is supplied only via the environment and
        // deliberately has NO in-repo default, so the repository never
        // names the production patrol account. Null = not configured;
        // consumers must fail explicitly instead of borrowing an
        // arbitrary account.
        'user_id' => is_numeric(env('SUZU_ENDPOINT_PROBE_USER_ID')) ? (int) env('SUZU_ENDPOINT_PROBE_USER_ID') : null,
        // sing-box binary used as the full-fidelity probe engine. When it
        // is missing, PHP-native probes run instead and Reality contracts
        // can only reach "degraded" (auth cannot be verified natively).
        'singbox_binary' => env('SUZU_ENDPOINT_SINGBOX_BINARY', '/usr/local/bin/sing-box'),
        // F-P-20-17: SingBoxKitProbe::tcpReachable only probes public
        // targets. Exact hostnames/IPs listed here (comma-separated
        // env) are the deliberate operator exception, default none.
        'tcp_allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('SUZU_ENDPOINT_PROBE_TCP_ALLOWED_HOSTS', ''))))),
        'connect_timeout' => (int) env('SUZU_ENDPOINT_CONNECT_TIMEOUT', 5),
        'io_timeout' => (int) env('SUZU_ENDPOINT_IO_TIMEOUT', 8),
        'singbox_timeout' => (int) env('SUZU_ENDPOINT_SINGBOX_TIMEOUT', 30),
        // Reachability + exit-IP checks performed through the probed node.
        'http_check_url' => env('SUZU_ENDPOINT_HTTP_CHECK_URL', 'https://www.gstatic.com/generate_204'),
        'ip_echo_url' => env('SUZU_ENDPOINT_IP_ECHO_URL', 'https://api.ipify.org'),
        // R2-P3-064 F-P-20-21: probe fingerprints are deployment
        // configuration, not source constants.
        'user_agent' => env('SUZU_ENDPOINT_PROBE_USER_AGENT', 'enterprise-kit-probe'),
        'ws_fallback_path' => env('SUZU_ENDPOINT_PROBE_WS_FALLBACK_PATH', '/SuzuWebSocket'),
    ],
];
