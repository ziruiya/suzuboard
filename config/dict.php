<?php

// FIX-G1 (M-7916/M-7904, FA-08): the register-email whitelist defaults are
// carried by configuration, not by literals baked into App\Utils\Dict.
// F-C-01-08: both default lists are deployment-overridable via
// DICT_EMAIL_WHITELIST_SUFFIXES / DICT_WITHDRAW_METHODS (comma-separated)
// so a deployment is not bound to the shipped market defaults; the
// fallback values below remain the settled policy defaults and changing
// them is a policy decision, not a code cleanup.
$list = static fn (string $envKey, array $fallback): array => array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env($envKey, implode(',', $fallback)))
)));

return [
    'email_whitelist_suffix_default' => $list('DICT_EMAIL_WHITELIST_SUFFIXES', [
        'gmail.com',
        'qq.com',
        '163.com',
        'yahoo.com',
        'sina.com',
        '126.com',
        'outlook.com',
        'yeah.net',
        'foxmail.com',
    ]),
    'withdraw_method_whitelist_default' => $list('DICT_WITHDRAW_METHODS', [
        '支付宝',
        'USDT',
        'Paypal',
    ]),
];
