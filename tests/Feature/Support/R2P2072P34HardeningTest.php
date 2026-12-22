<?php

namespace Tests\Feature\Support;

use App\Support\AbstractProtocol;
use App\Support\AppKeyGuard;
use App\Support\ProtocolManager;
use App\Utils\Helper;
use App\WebSocket\NodeWorker;
use RuntimeException;
use Tests\TestCase;

/**
 * R2-P2-072 (audit P-34) regression tests:
 *  F-P-34-01 AppKeyGuard exemption only for argv[1]
 *  F-P-34-11 ProtocolManager flag matching needs a boundary
 *  F-P-34-28 Helper::getServerKey enforces accept_legacy_key itself
 *  F-P-34-29 Helper::randomChar uses a CSPRNG
 *  F-P-34-36 NodeWorker node authentication is fail-closed
 */
class R2P2072P34HardeningTest extends TestCase
{
    // ---- F-P-34-01 -------------------------------------------------

    public function test_app_key_guard_exempts_only_when_command_is_argv1(): void
    {
        // Exempt command in argv[1]: may boot with a bad key.
        AppKeyGuard::assertValid('', 'production', true, ['artisan', 'key:generate']);
        AppKeyGuard::assertValid(AppKeyGuard::KNOWN_SAMPLE_KEY, 'production', true, ['artisan', 'xboard:install']);

        // Exempt name smuggled into a later argument position must NOT
        // disable the guard for an unrelated command.
        foreach ([
            ['artisan', 'migrate', 'key:generate'],
            ['artisan', 'queue:work', 'xboard:install'],
            ['artisan', 'key:generate:extra'],
        ] as $argv) {
            $thrown = false;
            try {
                AppKeyGuard::assertValid('', 'production', true, $argv);
            } catch (RuntimeException) {
                $thrown = true;
            }
            $this->assertTrue($thrown, 'guard was bypassed by argv: ' . json_encode($argv));
        }
    }

    // ---- F-P-34-11 -------------------------------------------------

    private function managerWith(array $classes): ProtocolManager
    {
        $manager = new ProtocolManager(app());
        $prop = new \ReflectionProperty(ProtocolManager::class, 'protocolClasses');
        $prop->setAccessible(true);
        $prop->setValue($manager, $classes);
        return $manager;
    }

    public function test_protocol_flag_matching_requires_boundary(): void
    {
        $manager = $this->managerWith([\App\Protocols\Clash::class, \App\Protocols\Shadowrocket::class]);

        // Legitimate shapes still match.
        $this->assertSame(\App\Protocols\Clash::class, $manager->matchProtocolClassName('clash'));
        $this->assertSame(\App\Protocols\Clash::class, $manager->matchProtocolClassName('clashforandroid/2.5'));
        $this->assertSame(\App\Protocols\Shadowrocket::class, $manager->matchProtocolClassName('mozilla/5.0 (compatible; shadowrocket/2.2)'));

        // Interior substrings of another word must not hijack routing.
        $this->assertNull($manager->matchProtocolClassName('xclashx'));
        $this->assertNull($manager->matchProtocolClassName('notshadowrocketx'));
        $this->assertNull($manager->matchProtocolClassName('unrelated-client'));
    }

    public function test_protocol_empty_flag_never_matches(): void
    {
        $manager = $this->managerWith([R2P2072EmptyFlagProtocol::class]);
        $this->assertNull($manager->matchProtocolClassName('clash'));
        $this->assertNull($manager->matchProtocolClassName('anything-at-all'));
    }

    // ---- F-P-34-28 -------------------------------------------------

    public function test_get_server_key_refuses_when_legacy_switch_off(): void
    {
        config(['ss2022.accept_legacy_key' => true]);
        $this->assertSame(
            base64_encode(substr(md5('2026-01-02 03:04:05'), 0, 32)),
            Helper::getServerKey('2026-01-02 03:04:05', 32)
        );

        config(['ss2022.accept_legacy_key' => false]);
        $this->expectException(RuntimeException::class);
        Helper::getServerKey('2026-01-02 03:04:05', 32);
    }

    // ---- F-P-34-29 -------------------------------------------------

    public function test_random_char_shape_and_csprng_source(): void
    {
        $plain = Helper::randomChar(64);
        $this->assertSame(64, strlen($plain));
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{64}\z/', $plain);

        $special = Helper::randomChar(64, true);
        $this->assertSame(64, strlen($special));

        // The randomness source cannot be distinguished behaviourally,
        // so pin it at the source level: random_int in, mt_rand/shuffle out.
        $src = file_get_contents(app_path('Utils/Helper.php'));
        $start = strpos($src, 'function randomChar');
        $this->assertNotFalse($start);
        $body = substr($src, $start, strpos($src, "\n    }", $start) - $start);
        $body = preg_replace('/^\s*\/\/.*$/m', '', $body); // ignore explanatory comments
        $this->assertStringContainsString('random_int(', $body);
        $this->assertStringNotContainsString('mt_rand', $body);
        $this->assertStringNotContainsString('shuffle', $body);
    }

    // ---- F-P-34-36 -------------------------------------------------

    public function test_node_credential_acceptance_is_fail_closed_allowlist(): void
    {
        $this->assertTrue(NodeWorker::nodeCredentialAccepted('node'));
        $this->assertTrue(NodeWorker::nodeCredentialAccepted('legacy'));
        foreach ([null, 'invalid', 'handshake', 'machine', '', 'NODE', 'unknown-future-class'] as $class) {
            $this->assertFalse(
                NodeWorker::nodeCredentialAccepted($class),
                'class must be rejected: ' . var_export($class, true)
            );
        }
    }
}

/** Stub protocol whose only flag is the empty string (F-P-34-11). */
class R2P2072EmptyFlagProtocol extends AbstractProtocol
{
    public $flags = [''];

    public function __construct()
    {
    }

    public function handle()
    {
    }
}
