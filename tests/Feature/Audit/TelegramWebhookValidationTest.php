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
    public function test_rejects_invalid_webhook_tokens(?string $secret, array $payload): void
    {
        $this->configureWebhookSecret($secret);

        $this->postJson(self::URI, $payload)->assertStatus(401);
    }

    public static function invalidTokens(): array
    {
        return [
            'wrong secret' => [self::WEBHOOK_SECRET, ['access_token' => 'fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210']],
            'md5 of bot token is not accepted' => [self::WEBHOOK_SECRET, ['access_token' => md5('some-bot-token-value')]],
            'empty configuration' => ['', ['access_token' => self::WEBHOOK_SECRET]],
            'missing configuration' => [null, ['access_token' => self::WEBHOOK_SECRET]],
            'blank configuration' => [' ', ['access_token' => self::WEBHOOK_SECRET]],
            'missing input' => [self::WEBHOOK_SECRET, []],
            'null input' => [self::WEBHOOK_SECRET, ['access_token' => null]],
            'integer input' => [self::WEBHOOK_SECRET, ['access_token' => 123]],
            'boolean input' => [self::WEBHOOK_SECRET, ['access_token' => true]],
            'array input' => [self::WEBHOOK_SECRET, ['access_token' => [self::WEBHOOK_SECRET]]],
            'object input' => [self::WEBHOOK_SECRET, ['access_token' => ['digest' => self::WEBHOOK_SECRET]]],
            'whitespace padding' => [self::WEBHOOK_SECRET, ['access_token' => ' ' . self::WEBHOOK_SECRET]],
        ];
    }

    private function configureWebhookSecret(?string $secret): void
    {
        config(['v2board.telegram_bot_token' => null, 'v2board.telegram_webhook_secret' => null]);
        $this->mock(Setting::class, function ($settings) use ($secret) {
            $settings->shouldReceive('get')->andReturnUsing(
                fn ($key) => $key === 'telegram_webhook_secret' ? $secret : null
            );
        });
    }
}
