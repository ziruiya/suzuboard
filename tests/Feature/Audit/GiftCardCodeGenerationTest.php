<?php

namespace Tests\Feature\Audit;

use App\Models\GiftCardCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GiftCardCodeGenerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_batch_preserves_prefix_format_and_has_unique_codes(): void
    {
        $batchId = GiftCardCode::batchGenerate(1, 256, ['prefix' => 'PROMO-']);
        $codes = GiftCardCode::where('batch_id', $batchId)->pluck('code');

        $this->assertCount(256, $codes);
        $this->assertCount(256, $codes->unique());
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/\APROMO-[0-9A-F]{12}\z/', $code);
        }
    }

    public function test_retries_a_candidate_that_already_exists(): void
    {
        $this->storeCollision();
        StubbedGiftCardCode::$bytes = [str_repeat("\x00", 6), str_repeat("\xab", 6)];

        $this->assertSame('GCABABABABABAB', StubbedGiftCardCode::generateCode());
        $this->assertSame([], StubbedGiftCardCode::$bytes);
    }

    public function test_throws_after_ten_collisions(): void
    {
        $this->storeCollision();
        StubbedGiftCardCode::$bytes = array_fill(0, 10, str_repeat("\x00", 6));

        try {
            StubbedGiftCardCode::generateCode();
            $this->fail('A colliding code was accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Unable to generate a unique gift card code.', $exception->getMessage());
            $this->assertSame([], StubbedGiftCardCode::$bytes);
        }
    }

    private function storeCollision(): void
    {
        GiftCardCode::create(['template_id' => 1, 'code' => 'GC000000000000']);
    }
}

class StubbedGiftCardCode extends GiftCardCode
{
    public static array $bytes = [];

    protected static function codeRandomBytes(): string
    {
        return array_shift(self::$bytes);
    }
}
