<?php

return [
    /*
     * FIX-P1: acceptance of the legacy SS2022 server key.
     *
     * The legacy key is derived from a node's created_at timestamp
     * (Helper::getServerKey — base64 of an MD5 prefix) and can be
     * enumerated offline by anyone who roughly knows when a node
     * was created. ServerKeyResolver therefore treats the stored
     * random key (v2_server.ss2022_key) as the only generated key
     * material, and consults the legacy derivation ONLY on the
     * acceptance side and ONLY while this switch is on.
     *
     * Default: false (R2-P1-01 / F-C-02-13) — the legacy derivation
     * is rejected everywhere (never accepted, never issued) unless
     * SS2022_ACCEPT_LEGACY_KEY=true is set explicitly for a bounded
     * migration window while the fleet is being backfilled
     * (ss2022:backfill-keys) and advanced through the dual-accept
     * stages. Once every shadowsocks node carries a stored key at
     * stage 3, remove the explicit opt-in again.
     */
    'accept_legacy_key' => filter_var(env('SS2022_ACCEPT_LEGACY_KEY', false), FILTER_VALIDATE_BOOLEAN),
];
