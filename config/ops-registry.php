<?php

// BRC Phase 1 (spec section A1) + FIX-F1 (friend-code comparison FA-01):
// this repository file is the STRUCTURE-ONLY template of the operations
// registry. It carries no operational values: no real issuance, portal,
// callback or machine-channel names ever live in version control.
//
// The effective registry is loaded at deployment time from the untracked
// local file storage/ops-registry.local.json (gitignored; whitelisted keys
// enforced by App\Services\OpsRegistryService). Copy
// config/ops-registry.local.example.json to that path and fill in the real
// values on the deployment host only.
//
// Fail-safe: the empty defaults below are invalid by construction (empty
// app_url, empty hosts), and OpsRegistryService refuses to resolve from
// this file while the deployment source is absent, so the template can
// never be served or published in place of the real registry. Consumers
// must read the effective config through OpsRegistryService only;
// portal_hosts / issuance_hosts are derived views of hosts[] and must
// never be hand maintained as a second source of truth (design v2
// section 1.2 + R3-A M02).

return [
    'version' => 1,
    'updated_at' => '2026-12-20',
    'updated_by' => 'ops-registry-template',

    // Real value: supplied by the deployment source (app_url is on the
    // override whitelist). Empty here on purpose.
    'app_url' => '',

    'brand' => [
        'logo_url' => '',
        'site_name' => '',
        'subscribe_title' => '',
    ],

    'download_urls' => [
        'android' => null,
        'windows' => null,
        'macos' => null,
        'macos_intel' => null,
        'ios' => null,
    ],

    // The one canonical asset record list, supplied in full by the
    // deployment source (hosts is on the override whitelist and replaces
    // this list wholesale). status: active|retired|observing,
    // role: portal|issuance|callback|machine|observing,
    // probe: subscribe_pull|http200|callback_path|observe_only.
    // Entry shape (example values only):
    //   ['host' => 's1.example.com', 'status' => 'active', 'role' => 'issuance', 'probe' => 'subscribe_pull'],
    //   ['host' => 'www.example.com', 'status' => 'active', 'role' => 'portal', 'probe' => 'http200'],
    //   ['host' => 'cb.example.com', 'status' => 'active', 'role' => 'callback', 'probe' => 'callback_path'],
    'hosts' => [
    ],

    // Read-only observation section: this phase does not touch the machine
    // channel; its redesign is evaluated in phase 4. The real panel_url is
    // supplied by the deployment source (machine_channel is on the
    // override whitelist).
    'machine_channel' => [
        'panel_url' => '',
        'note' => 'Read-only observation only in BRC phase 1; evaluated in phase 4.',
    ],

    // Secret references: name -> registered path mapping only. No secret
    // values are ever stored here. Resolution fails loud on unknown names
    // (design v2 section 2.3 DR-20). Actual entries arrive with the phase 2
    // / G0-2 inventory; this phase ships the structure and an empty table.
    'secret_refs' => [
    ],
];
