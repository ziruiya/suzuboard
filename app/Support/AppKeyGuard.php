<?php

namespace App\Support;

use RuntimeException;

/**
 * Fail-closed guard for the application encryption key (D-P1-04).
 *
 * .env.example previously shipped a hard-coded, publicly known APP_KEY.
 * Any deployment that copied it without regenerating could have its
 * cookies / sessions / encrypt() payloads forged by anyone who has read
 * this repository. The application therefore refuses to boot while the
 * configured key is empty or equals that known sample value.
 *
 * The check lives here (invoked from SettingServiceProvider::boot) rather
 * than in config/app.php so it cannot be bypassed by config caching and
 * does not depend on the config file's contents.
 */
class AppKeyGuard
{
    /** The sample APP_KEY that shipped in .env.example up to v1.4.56. */
    public const KNOWN_SAMPLE_KEY = 'base64:PZXk5vTuTinfeEVG5FpYv2l6WEhLsyvGpiWK7IgJJ60=';

    /** Commands that must be able to run in order to *fix* a bad key.
     *  Exemption applies only when the command itself is argv[1]
     *  (F-P-34-01): an exempt name appearing in any later argument
     *  position must not disable the guard for an unrelated command. */
    private const EXEMPT_COMMANDS = ['xboard:install', 'key:generate'];

    public static function check(): void
    {
        $argv = $_SERVER['argv'] ?? [];
        self::assertValid(
            config('app.key'),
            app()->environment(),
            app()->runningInConsole(),
            is_array($argv) ? $argv : []
        );
    }

    /**
     * @param mixed $key
     * @param string[] $argv
     */
    public static function assertValid($key, string $environment, bool $runningInConsole, array $argv): void
    {
        if ($environment === 'testing') {
            return;
        }

        if ($runningInConsole && in_array($argv[1] ?? null, self::EXEMPT_COMMANDS, true)) {
            // Installing / generating a key must stay possible with a bad key.
            return;
        }

        if (!is_string($key) || trim($key) === '' || $key === self::KNOWN_SAMPLE_KEY) {
            throw new RuntimeException(
                'APP_KEY is empty or equals the publicly known sample key previously shipped in .env.example. '
                . 'Refusing to boot (fail-closed). Generate a unique key for this installation: php artisan key:generate'
            );
        }
    }
}
