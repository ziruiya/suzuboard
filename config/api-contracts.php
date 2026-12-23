<?php

// Dotted paths describe response objects, [] denotes array items. Protocol
// documents and provider-specific bodies are opaque at the HTTP boundary.
$entries = [];
$add = static function (
    string $name, string $methods, string $path, string $subject,
    ?string $scope = null, ?array $codes = null, ?string $writes = null,
    ?array $fields = null, ?string $version = null
) use (&$entries): void {
    $entries[$name] = [
        'name' => $name, 'methods' => explode('|', $methods), 'path' => $path,
        'auth_subject' => $subject, 'object_authorization' => $scope,
        'status_codes' => $codes, 'write_idempotency' => $writes,
        'compat_version' => $version, 'response_fields' => $fields,
        'field_policy' => $scope === null ? 'registered-only' : 'full',
        'deprecated_fields' => [],
    ];
};
$nested = static fn (string $prefix, string $fields) =>
    array_map(static fn ($field) => $prefix . $field, explode(' ', $fields));
$envelope = ['status', 'message', 'data', 'error'];
$payload = static fn (string $fields) => array_merge($envelope, $nested('data.', $fields));
$client = 'current or live previous subscription token; account unbanned';
foreach (['subscribe.pull' => '/{subscribe_path}/{token}', 'subscribe.legacy' => '/api/v1/client/subscribe'] as $name => $path) {
    $add($name, 'GET', $path, $client, 'owner subscription and available nodes', [200, 403],
        'read; counts successful previous pulls', ['body', 'Content-Type', 'Content-Disposition', 'Cache-Control',
            'subscription-userinfo', 'profile-title', 'profile-update-interval', 'profile-web-page-url'], 'v1');
}
$add('client.getConfig', 'GET', '/api/v1/client/app/getConfig', $client, 'owner nodes', [200, 403],
    'read; counts successful previous pulls', ['body'], 'v1');
$add('client.getVersion', 'GET', '/api/v1/client/app/getVersion', $client, 'client platform', [200, 403],
    'read', $payload('version download_url windows_version windows_download_url macos_version macos_download_url android_version android_download_url'), 'v1');
$add('payment.notify', 'GET|POST', '/api/v1/guest/payment/notify/{method}/{uuid}', 'verified payment provider',
    'verified trade, payment attempt and receipt', [200, 400, 422, 500], 'deduplicate callback receipt',
    array_merge(['body'], $envelope), 'v1');
// PaymentService::pay sends the browser to a fragment, unseen by the server.
$add('payment.return', 'GET', '/#/order/{trade_no}', 'browser', 'SPA shell; order API requires owner',
    [200], 'navigation only; cannot settle payment', ['body'], 'v1');
foreach (['v1', 'v2'] as $v) {
    $user = "/api/$v/user";
    $suffix = $v === 'v1' ? '' : '.v2';
    $add('user.info' . $suffix, 'GET', "$user/info", 'user', 'self', [200, 400, 403], 'read',
        $payload('email transfer_enable last_login_at created_at banned remind_expire remind_traffic expired_at balance commission_balance plan_id discount commission_rate telegram_id uuid avatar_url'), $v);
    $add('user.resetSecurity' . $suffix, 'GET|POST', "$user/resetSecurity", 'user + password', 'self',
        [200, 400, 403, 422], 'rotates on each success', $payload('subscribe_url client_update_notice'), $v);
    $add('user.revokePrevToken' . $suffix, 'POST', "$user/revokePrevToken", 'user', 'self',
        [200, 403], 'idempotent clear', $payload('revoked'), $v);
    foreach (['login', 'register'] as $action) {
        $add("auth.$action" . $suffix, 'POST', "/api/$v/passport/auth/$action", 'guest');
    }
}
$add('user.getSubscribe', 'GET', '/api/v1/user/getSubscribe', 'user', 'self', [200, 400, 403], 'read',
    $payload('plan_id token expired_at u d transfer_enable email uuid device_limit speed_limit next_reset_at prev_token_expires_at token_migrated_at created_at token_grace token_notice token_migration plan subscribe_url reset_day'), 'v1');
$admin = '/api/v2/{secure_path}';
$add('admin.user.update', 'POST', "$admin/user/update", 'admin', 'target user id',
    [200, 400, 403, 422, 500], 'mutation; do not replay', $envelope, 'v2');
$add('admin.user.ban', 'POST', "$admin/user/ban", 'admin', 'selected users',
    [200, 403, 422, 500], 'set banned state', $envelope, 'v2');
$add('admin.payment.fetch', 'GET', "$admin/payment/fetch", 'admin', 'all payment configurations',
    [200, 403], 'read', array_merge($envelope, $nested('data[].',
        'id uuid payment name icon config notify_domain handling_fee_fixed handling_fee_percent enable sort created_at updated_at notify_url')), 'v2');
$add('admin.payment.save', 'POST', "$admin/payment/save", 'admin', 'existing payment id or create',
    [200, 400, 403, 422, 500], 'create not idempotent; update by id', $envelope, 'v2');

$machine = '/api/v2/server/machine';
$agent = 'active machine id + token';
$codes = [200, 403, 422];
$add('relay.config', 'POST', "$machine/relay/config", $agent, 'own latest outbox', $codes, 'read',
    array_merge(['protocol', 'machine_id', 'version', 'hash', 'config'],
        $nested('config.', 'protocol machine_id relay_enabled machine_status generated_at rules version'),
        $nested('config.rules[].', 'rule_code name transport listen_ip listen_port target_type target_node_id target_host target_port target_resolve_mode allowlist_cidrs max_connections udp_max_sessions udp_idle_timeout_sec drain_timeout_sec buffer_bytes rate_in_bps rate_out_bps burst_bytes')), 'relay.config.v1');
$add('relay.ack', 'POST', "$machine/relay/ack", $agent, 'own outbox version and optional hash', $codes,
    'monotonic applied version', ['data', 'status', 'message'], 'relay.config.v1');
$add('relay.traffic', 'POST', "$machine/relay/traffic", $agent, 'own rule codes', $codes,
    'deduplicate by machine, rule, boot and sequence',
    ['data', 'data.accepted', 'data.duplicates', 'data.rejected', 'data.rejected_batches',
        ...$nested('data.rejected_batches[].', 'rule_code boot_id seq reason')], 'v2');
$add('machine.nodes', 'POST', "$machine/nodes", $agent, 'own deliverable nodes', $codes, 'read',
    ['nodes', 'nodes[].id', 'nodes[].name', 'nodes[].type', 'base_config', 'base_config.push_interval', 'base_config.pull_interval'], 'v2');
$add('machine.status', 'POST', "$machine/status", $agent, 'self', $codes, 'heartbeat and history sample per call', ['data'], 'v2');

foreach (['v1' => '/api/v1/server/UniProxy', 'v2' => '/api/v2/server'] as $v => $base) {
    $prefix = $v === 'v1' ? 'uniproxy' : 'uniproxy.v2';
    $subject = $v === 'v1' ? 'server token' : 'server token or active machine id + token';
    $scope = 'deliverable node; machine credentials restricted to owned nodes';
    $read = [200, 304, 400, 401, 403, 404, 422];
    $add("$prefix.config", 'GET', "$base/config", $subject, $scope . '; cert_config.key_content only for node-bound credentials (per-node credential or owning machine), withheld from the legacy global server token', $read, 'conditional snapshot read',
        explode(' ', 'ETag state_revision base_config base_config.push_interval base_config.pull_interval protocol listen_ip server_port network networkSettings host cipher server_key server_keys plugin plugin_opts tls tls_settings flow decryption version up_mbps down_mbps obfs obfs-password congestion_control auth_timeout heartbeat zero_rtt_handshake server_name padding_scheme multiplex transport traffic_pattern routes custom_outbounds custom_routes cert_config cert_config.cert_mode cert_config.cert_content'), $v);
    // F-C-01-01: cert_config.key_content (TLS private key material) is not a
    // plain response field. It is registered as a conditional field so the
    // contract itself records that only node-bound credentials receive it;
    // the runtime gate is NodeCredentialService::mayReceiveKeyContent().
    $entries["$prefix.config"]['conditional_fields'] = [
        ['field' => 'cert_config.key_content', 'condition' => 'node-bound credentials only (per-node credential or owning machine); withheld from the legacy global server token and from unclassified callers'],
    ];
    $add("$prefix.user", 'GET', "$base/user", $subject, $scope, $read, 'read and touch node',
        ['ETag', 'state_revision', 'users', ...$nested('users[].', 'id uuid speed_limit device_limit speed_limit_bps')], $v);
    $add("$prefix.push", 'POST', "$base/push", $subject, $scope, [200, 400, 401, 403, 409, 422, 500],
        'identified batches deduplicated; legacy reports not replay-safe', $envelope, $v);
}
foreach (['save', 'checkout', 'cancel', 'check', 'detail', 'fetch', 'getPaymentMethod'] as $action) {
    $add("order.$action", in_array($action, ['save', 'checkout', 'cancel'], true) ? 'POST' : 'GET',
        "/api/v1/user/order/$action", 'user');
}
foreach (['user', 'guest'] as $subject) {
    $add("$subject.plan.fetch", 'GET', "/api/v1/$subject/plan/fetch", $subject);
}
return $entries;
