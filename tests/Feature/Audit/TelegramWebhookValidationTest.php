<?php

namespace Tests\Feature\Audit;

use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TelegramWebhookValidationTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const URI = '/api/v1/guest/telegram/webhook';

    public function test_accepts_the_configured_webhook_secret(): void
    {
        $this->configureWebhookSecret(self::WEBHOOK_SECRET);

        $this->postJson(self::URI . '?access_token=' . self::WEBHOOK_SECRET)->assertOk();
    }

    #[DataProvider('invalidTokens')]
    public function test_rejects_invalid_webhook_tokens(?string $secret, ?string $querySuffix): void
    {
        $this->configureWebhookSecret($secret);

        // F-TP-02-01: every token travels in the QUERY STRING, the same
        // channel the positive case uses. The previous version sent the
        // reject tokens in the JSON body while the positive case used
        // the query string, so a query-only controller would have
        // rejected them for "token missing" rather than "token
        // mismatch" - the secret comparison itself could have broken
        // without any reject case noticing (weak oracle).
        $uri = $querySuffix === null ? self::URI : self::URI . '?' . $querySuffix;
        $this->postJson($uri)->assertStatus(401);
    }

    public static function invalidTokens(): array
    {
        // Values are raw query-string suffixes (already url-encoded
        // where the value needs it), so each case reaches the
        // controller through exactly the channel under test.
        return [
            'wrong secret' => [self::WEBHOOK_SECRET, 'access_token=fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210'],
            'md5 of bot token is not accepted' => [self::WEBHOOK_SECRET, 'access_token=' . md5('some-bot-token-value')],
            'empty configuration' => ['', 'access_token=' . self::WEBHOOK_SECRET],
            'missing configuration' => [null, 'access_token=' . self::WEBHOOK_SECRET],
            'blank configuration' => [' ', 'access_token=' . self::WEBHOOK_SECRET],
            'missing input' => [self::WEBHOOK_SECRET, null],
            'empty input' => [self::WEBHOOK_SECRET, 'access_token='],
            'integer input' => [self::WEBHOOK_SECRET, 'access_token=123'],
            'boolean input' => [self::WEBHOOK_SECRET, 'access_token=1'],
            'array input' => [self::WEBHOOK_SECRET, 'access_token%5B%5D=' . self::WEBHOOK_SECRET],
            'object input' => [self::WEBHOOK_SECRET, 'access_token%5Bdigest%5D=' . self::WEBHOOK_SECRET],
            'whitespace padding' => [self::WEBHOOK_SECRET, 'access_token=%20' . self::WEBHOOK_SECRET],
        ];
    }

    private function configureWebhookSecret(?string $secret): void
    {
        config(['suzu.telegram_bot_token' => null, 'suzu.telegram_webhook_secret' => null]);
        $this->mock(Setting::class, function ($settings) use ($secret) {
            $settings->shouldReceive('get')->andReturnUsing(
                fn ($key) => $key === 'telegram_webhook_secret' ? $secret : null
            );
        });
    }
}
