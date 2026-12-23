<?php

/*
 * GLOBAL-ENTRY-20261221: same-origin relay settings for the panel's
 * global-site entry (design: hidden_files/global-entry-20261221).
 *
 * The user SPA cannot call browser-api directly (its responses carry
 * no CORS headers and the panel is served from rotating issuance
 * names), so SsoController relays the signed-ticket call server-side.
 *
 * browser_api_base: loopback base of the browser-api service on the
 * panel host. global_origin: the ONLY target origin this relay will
 * ever request a ticket for. It is a server-side constant on purpose:
 * the endpoint accepts no origin from the client, so there is no
 * open-redirect or allowlist-bypass surface. NO real secret lives
 * here - the relay forwards the caller's own login credential and
 * browser-api re-verifies it against /user/info by itself.
 */
return [
    'browser_api_base' => rtrim((string) env('SSO_BROWSER_API_BASE', 'http://127.0.0.1:7099'), '/'),
    'global_origin' => rtrim((string) env('SSO_GLOBAL_ORIGIN', 'https://global.example.com'), '/'),
    'ticket_timeout_seconds' => max(1, min(30, (int) env('SSO_TICKET_TIMEOUT_SECONDS', 5))),
];
