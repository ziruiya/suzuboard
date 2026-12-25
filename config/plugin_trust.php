<?php

/*
 * F-P-07-25 (wave7 T2B): plugin upload trust anchor. Previously
 * PluginManager::upload relied on archive hygiene checks only — any
 * admin-uploaded zip was trusted. Uploads now fail closed: the zip's
 * SHA-256 must be pinned here, keyed by the plugin code from its
 * config.json, before the package is published. Register a digest
 * only for builds obtained through the signed release process.
 *
 * 🔴 Deployment note: plugin uploads are refused until the digest of
 * each intended package is registered below (or supplied via the
 * PLUGIN_TRUST_DIGESTS env JSON object). This is the intended
 * fail-closed behaviour of the upgrade batch, not a regression.
 */
return [
    'pinned_digests' => json_decode((string) env('PLUGIN_TRUST_DIGESTS', '{}'), true) ?: [
        // 'plugin_code' => 'sha256-of-the-release-zip',
    ],
];
