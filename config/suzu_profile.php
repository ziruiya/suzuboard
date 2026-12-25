<?php

/*
 * F-P-11-10 (wave7 T2B upgrade batch): the suzu_profile contract —
 * profile codes, their matching wire protocol/transport, the relay
 * policy and rollout stage enums, and the validator messages — lives
 * here as configuration instead of being hard-coded inside
 * ServerSave. Values are byte-identical to the previous in-code
 * contract; changing a profile is now a config change, not a code
 * change to the request class.
 */
return [
    'codes' => ['sw1', 'ss1'],
    'relay_policies' => ['required', 'optional', 'direct'],
    'rollout_stages' => ['draft', 'staging', 'canary', 'production', 'disabled'],

    // code => [expected node type, expected transport]
    'profiles' => [
        'sw1' => ['vless', 'ws'],
        'ss1' => ['trojan', 'grpc'],
    ],

    'messages' => [
        'protocol_mismatch' => 'Suzu profile requires its matching wire protocol and transport.',
        'tls_required' => 'Suzu profile requires verified certificate TLS.',
        'sw1_network' => 'SW1 requires WebSocket path and Host.',
        'ss1_service_name' => 'SS1 requires a valid gRPC serviceName.',
        'production_promotion' => 'Promote using a separately approved rollout operation.',
    ],
];
