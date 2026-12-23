<?php

// F-C-01-13: modern mailer structure ('default' + 'mailers') as required
// by the current framework. The legacy single-layer keys below the
// 'mailers' block are kept in sync for App\Services\MailService, which
// reads and overrides them from admin settings; both layers are built
// from the same env values so they cannot drift apart.
$smtpHost = env('MAIL_HOST', 'smtp.mailgun.org');
$smtpPort = (int) env('MAIL_PORT', 587);
$smtpEncryption = env('MAIL_ENCRYPTION', 'tls');
$smtpUsername = env('MAIL_USERNAME');
$smtpPassword = env('MAIL_PASSWORD');
$fromAddress = env('MAIL_FROM_ADDRESS', 'hello@example.com');
$fromName = env('MAIL_FROM_NAME', 'Example');

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    */

    'default' => env('MAIL_MAILER', env('MAIL_DRIVER', 'smtp')),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    */

    'mailers' => [
        'smtp' => [
            'transport' => 'smtp',
            'host' => $smtpHost,
            'port' => $smtpPort,
            'encryption' => $smtpEncryption,
            'username' => $smtpUsername,
            'password' => $smtpPassword,
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN'),
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    */

    'from' => [
        'address' => $fromAddress,
        'name' => $fromName,
    ],

    /*
    |--------------------------------------------------------------------------
    | Markdown Mail Settings
    |--------------------------------------------------------------------------
    */

    'markdown' => [
        'theme' => 'default',

        'paths' => [
            resource_path('views/vendor/mail'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Legacy single-layer keys (kept for MailService / admin settings)
    |--------------------------------------------------------------------------
    */

    'driver' => env('MAIL_MAILER', env('MAIL_DRIVER', 'smtp')),

    'host' => $smtpHost,

    'port' => $smtpPort,

    'encryption' => $smtpEncryption,

    'username' => $smtpUsername,

    'password' => $smtpPassword,

    'sendmail' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs'),

    'log_channel' => env('MAIL_LOG_CHANNEL'),

];
