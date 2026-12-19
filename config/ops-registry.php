<?php

// BRC Phase 1 (spec section A1): the single canonical operations registry
// (repo default layer, versioned in Git). Production overrides live in
// storage/ops-registry.local.json and may only touch the whitelisted keys
// enforced by App\Services\OpsRegistryService. Consumers must read the
// effective config through OpsRegistryService only; portal_hosts /
// issuance_hosts are derived views of hosts[] and must never be hand
// maintained as a second source of truth (design v2 section 1.2 + R3-A M02).
//
// Initial values are an equal-value migration of the production state
// read back on 2026-12-15 (INV-8, panel inv8-production-binding.md):
// app_url / logo from v2_settings, hosts from sentinel truth table
// v3-20261215 + the HB batch live lists, downloads from suzu-home.js.

return [
    'version' => 1,
    'updated_at' => '2026-12-15',
    'updated_by' => 'brc-phase1-ops-registry',

    // FP-09 batch D (2026-12-18): was https://www.suzu.life — that name is
    // confirmed DNS-polluted and retired as a dependency; the current
    // portal face is www.suzu.party (an active portal host below, so the
    // M02 app_url <-> hosts validation still passes). A production
    // ops-registry.local.json override carrying the old value would keep
    // winning over this default (app_url is on the override whitelist);
    // dropping that override is a deployment-window action, see the
    // batch D record.
    'app_url' => 'https://www.suzu.party',

    'brand' => [
        'logo_url' => 'https://www.suzu.party/download/bell-logo.png',
        // Production v2_settings has no dedicated subscribe_title key; both
        // values below are the production app_name read back on 2026-12-15.
        'site_name' => '用户中心',
        'subscribe_title' => '用户中心',
    ],

    'download_urls' => [
        'android' => '/app/SuzuProxy.apk',
        'windows' => '/app/Clash.Verge_2.5.10_x64-setup.exe',
        'macos' => '/app/Clash.Verge_2.5.10_aarch64.dmg',
        'macos_intel' => '/app/Clash.Verge_2.5.10_x64.dmg',
        'ios' => null,
    ],

    // The one canonical asset record list. status: active|retired|observing,
    // role: portal|issuance|callback|machine|observing,
    // probe: subscribe_pull|http200|callback_path|observe_only.
    'hosts' => [
        ['host' => 's1.suzu.party', 'status' => 'active', 'role' => 'issuance', 'probe' => 'subscribe_pull'],
        ['host' => 's2.suzu.party', 'status' => 'active', 'role' => 'issuance', 'probe' => 'subscribe_pull'],
        ['host' => 's3.suzu.party', 'status' => 'active', 'role' => 'issuance', 'probe' => 'subscribe_pull'],
        ['host' => 's4.suzu.party', 'status' => 'active', 'role' => 'issuance', 'probe' => 'subscribe_pull'],
        ['host' => 'web.suzu.party', 'status' => 'active', 'role' => 'portal', 'probe' => 'http200'],
        ['host' => 'proxy.suzu.party', 'status' => 'active', 'role' => 'portal', 'probe' => 'http200'],
        ['host' => 'www.suzu.party', 'status' => 'active', 'role' => 'portal', 'probe' => 'http200'],
        // Also the machine-channel landing host; registered only, this phase
        // does not change the machine channel (see machine_channel below).
        ['host' => 'www.suzu.life', 'status' => 'active', 'role' => 'portal', 'probe' => 'http200', 'note' => 'machine channel landing, registered only'],
        // Callback host: ownership belongs to the payment change flow. The
        // normal publish path must never change it (R3-A M02); OpsRegistry
        // publish enforces this and audits attempts.
        ['host' => 'cb.suzu.party', 'status' => 'active', 'role' => 'callback', 'probe' => 'callback_path', 'note' => 'payment callback, owned by payment change flow'],
        // cilipay is an independent system: registered for observation only,
        // never managed from here.
        ['host' => 'sub.cilipay.com', 'status' => 'observing', 'role' => 'observing', 'probe' => 'observe_only', 'note' => 'cilipay independent system, registered only'],
        ['host' => 'pay.cilipay.com', 'status' => 'observing', 'role' => 'observing', 'probe' => 'observe_only', 'note' => 'cilipay independent system, registered only'],
        // Apex observed with a fake-IP pool anomaly on 2026-12-15; observation only.
        ['host' => 'suzu.life', 'status' => 'observing', 'role' => 'portal', 'probe' => 'observe_only', 'note' => 'apex, anomaly observed 2026-12-15'],
        // Retired names (DNS polluted / removed from issuance): observation only.
        ['host' => 'su1b.suzu.life', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
        ['host' => 'sub.suzu.life', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
        ['host' => 'www.nopei.com', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
        ['host' => 'web.nopei.com', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
        ['host' => 'proxy.nopei.com', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
        ['host' => 'sub.nopei.com', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
        ['host' => 's1.nopei.com', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
        ['host' => 's2.nopei.com', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
        ['host' => 'api.nopei.com', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
        ['host' => 'mail.nopei.com', 'status' => 'observing', 'role' => 'observing', 'probe' => 'observe_only'],
        ['host' => 'login.nopei.com', 'status' => 'observing', 'role' => 'observing', 'probe' => 'observe_only'],
    ],

    // Read-only observation section: this phase does not touch the machine
    // channel; its redesign is evaluated in phase 4.
    'machine_channel' => [
        'panel_url' => 'https://www.suzu.life',
        'note' => 'Read-only observation only in BRC phase 1; evaluated in phase 4.',
    ],

    // Secret references: name -> registered path mapping only. No secret
    // values are ever stored here. Resolution fails loud on unknown names
    // (design v2 section 2.3 DR-20). Actual entries arrive with the phase 2
    // / G0-2 inventory; this phase ships the structure and an empty table.
    'secret_refs' => [
    ],
];
