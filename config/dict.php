<?php

// FIX-G1 (M-7916/M-7904, FA-08): the register-email whitelist defaults are
// carried by configuration, not by literals baked into App\Utils\Dict.
// The suffix list itself is settled policy: do not add or remove entries
// here without an explicit policy decision.
return [
    'email_whitelist_suffix_default' => [
        'gmail.com',
        'qq.com',
        '163.com',
        'yahoo.com',
        'sina.com',
        '126.com',
        'outlook.com',
        'yeah.net',
        'foxmail.com',
    ],
    'withdraw_method_whitelist_default' => [
        '支付宝',
        'USDT',
        'Paypal',
    ],
];
