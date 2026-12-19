<?php

namespace Tests\Feature\Audit;

use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TelegramWebhookValidationTest extends TestCase
{
    use RefreshDatabase;

    private const BOT_TOKEN = '123:telegram-test-token';
    private const URI = '/api/v1/guest/telegram/webhook';

    public function test_accepts_the_configured_digest(): void
    {
        $this->configureBotToken(self::BOT_TOKEN);

        $this->postJson(self::URI . '?access_token=' . md5(self::BOT_TOKEN))->assertOk();
    }

    #[DataProvider('invalidTokens')]
    public function test_rejects_invalid_webhook_tokens(?string $botToken, array $payload): void
    {
        $this->configureBotToken($botToken);

        $this->postJson(self::URI, $payload)->assertStatus(401);
    }

    public static function invalidTokens(): array
    {
        return [
            'wrong digest' => [self::BOT_TOKEN, ['access_token' => md5('other')]],
            'empty configuration' => ['', ['access_token' => md5('')]],
            'missing configuration' => [null, ['access_token' => md5('')]],
            'blank configuration' => [' ', ['access_token' => md5(' ')]],
            'missing input' => [self::BOT_TOKEN, []],
            'null input' => [self::BOT_TOKEN, ['access_token' => null]],
            'integer input' => [self::BOT_TOKEN, ['access_token' => 123]],
            'boolean input' => [self::BOT_TOKEN, ['access_token' => true]],
            'array input' => [self::BOT_TOKEN, ['access_token' => [md5(self::BOT_TOKEN)]]],
            'object input' => [self::BOT_TOKEN, ['access_token' => ['digest' => md5(self::BOT_TOKEN)]]],
            'whitespace padding' => [self::BOT_TOKEN, ['access_token' => ' ' . md5(self::BOT_TOKEN)]],
        ];
    }

    private function configureBotToken(?string $token): void
    {
        config(['v2board.telegram_bot_token' => null]);
        $this->mock(Setting::class, function ($settings) use ($token) {
            $settings->shouldReceive('get')->andReturnUsing(
                fn ($key) => $key === 'telegram_bot_token' ? $token : null
            );
        });
    }
}
