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
     * Default: true — behaviour is unchanged while the fleet is
     * being backfilled (ss2022:backfill-keys) and advanced through
     * the dual-accept stages. Once every shadowsocks node carries
     * a stored key at stage 3, set SS2022_ACCEPT_LEGACY_KEY=false
     * in the deployment window: the legacy derivation is then
     * rejected everywhere (never accepted, never issued).
     */
    'accept_legacy_key' => filter_var(env('SS2022_ACCEPT_LEGACY_KEY', true), FILTER_VALIDATE_BOOLEAN),
];
