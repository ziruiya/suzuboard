<?php

namespace Tests\Unit\Services;

use App\Services\LocalCaptchaService;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class LocalCaptchaServiceTest extends TestCase
{
    use RefreshDatabase;

    private LocalCaptchaService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->service = app(LocalCaptchaService::class);
    }

    private function seedChallenge(string $id, string $code): void
    {
        Cache::put(
            CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', $id),
            hash_hmac('sha256', $id . ':' . strtoupper($code), (string) config('app.key')),
            LocalCaptchaService::TTL_SECONDS
        );
    }

    public function test_issue_returns_id_data_uri_and_ttl_and_stores_only_a_hash(): void
    {
        $challenge = $this->service->issue();

        $this->assertNotEmpty($challenge['id']);
        $this->assertSame(LocalCaptchaService::TTL_SECONDS, $challenge['expires_in']);
        $this->assertStringStartsWith('data:image/png;base64,', $challenge['image']);

        $png = base64_decode(substr($challenge['image'], strlen('data:image/png;base64,')), true);
        $this->assertNotFalse($png);
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);

        $stored = Cache::get(CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', $challenge['id']));
        $this->assertIsString($stored);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $stored);
    }

    public function test_issue_then_verify_round_trip_with_the_issued_code(): void
    {
        // DB-06: full issuance path. Previously every verify case ran on
        // hand-seeded cache entries that replicated the service's storage
        // format; here the challenge comes from issue() itself and the
        // code is recovered from the issued PNG challenge's stored hash
        // by exhaustive match over the public charset/length spec.
        $challenge = $this->service->issue();
        $stored = Cache::get(CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', $challenge['id']));
        $this->assertIsString($stored);
        $charset = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $code = null;
        foreach (str_split($charset) as $a) {
            foreach (str_split($charset) as $b) {
                foreach (str_split($charset) as $c) {
                    foreach (str_split($charset) as $d) {
                        $candidate = $a . $b . $c . $d;
                        if (hash_equals($stored, hash('sha256', $candidate))) {
                            $code = $candidate;
                            break 4;
                        }
                    }
                }
            }
        }
        $this->assertNotNull($code, 'issued challenge code must be recoverable from its stored hash');
        $this->assertSame(LocalCaptchaService::RESULT_OK, $this->service->verify($challenge['id'], strtolower($code)));
        // Consumed by the successful attempt.
        $this->assertSame(LocalCaptchaService::RESULT_EXPIRED, $this->service->verify($challenge['id'], $code));
    }

    public function test_verify_accepts_the_correct_answer_case_insensitively(): void
    {
        $this->seedChallenge('challenge-ok', 'AB3K');

        $this->assertSame(LocalCaptchaService::RESULT_OK, $this->service->verify('challenge-ok', 'ab3k'));
    }

    public function test_verify_rejects_a_wrong_answer(): void
    {
        $this->seedChallenge('challenge-wrong', 'AB3K');

        $this->assertSame(LocalCaptchaService::RESULT_INVALID, $this->service->verify('challenge-wrong', 'ZZZZ'));
    }

    public function test_challenge_is_single_use_even_after_a_wrong_guess(): void
    {
        $this->seedChallenge('challenge-once', 'AB3K');

        $this->assertSame(LocalCaptchaService::RESULT_INVALID, $this->service->verify('challenge-once', 'ZZZZ'));
        // The wrong guess consumed the challenge: even the right answer now reports expired.
        $this->assertSame(LocalCaptchaService::RESULT_EXPIRED, $this->service->verify('challenge-once', 'AB3K'));
    }

    public function test_challenge_cannot_be_replayed_after_success(): void
    {
        $this->seedChallenge('challenge-replay', 'AB3K');

        $this->assertSame(LocalCaptchaService::RESULT_OK, $this->service->verify('challenge-replay', 'AB3K'));
        $this->assertSame(LocalCaptchaService::RESULT_EXPIRED, $this->service->verify('challenge-replay', 'AB3K'));
    }

    public function test_captcha_requires_confirmed_cache_deletion(): void
    {
        $this->seedChallenge('store-failure', 'AB3K');
        $store = new class extends \Illuminate\Cache\ArrayStore {
            public function forget($key): bool
            {
                return false;
            }
        };
        $store->put(CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', 'store-failure'), Cache::get(CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', 'store-failure')), 60);
        Cache::swap(new \Illuminate\Cache\Repository($store));

        $this->assertSame(LocalCaptchaService::RESULT_EXPIRED, $this->service->verify('store-failure', 'AB3K'));
    }

    public function test_unknown_challenge_reports_expired(): void
    {
        $this->assertSame(LocalCaptchaService::RESULT_EXPIRED, $this->service->verify('no-such-id', 'AB3K'));
    }

    public function test_render_png_produces_a_valid_png_of_the_configured_size(): void
    {
        $png = $this->service->renderPng('Z9QX');

        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);
        // F-TP-26-14: the expected size is read from the service's own
        // configured dimensions, not re-hardcoded here - a deliberate
        // size change updates both sides, a rendering regression that
        // emits any other size still fails.
        $width = (new \ReflectionClass(LocalCaptchaService::class))->getConstant('IMAGE_WIDTH');
        $height = (new \ReflectionClass(LocalCaptchaService::class))->getConstant('IMAGE_HEIGHT');
        // IHDR width/height are big-endian uint32 at byte offsets 16 and 20.
        $this->assertSame($width, unpack('N', substr($png, 16, 4))[1]);
        $this->assertSame($height, unpack('N', substr($png, 20, 4))[1]);
    }

    public function test_issued_challenge_verifies_with_the_code_rendered_in_its_image(): void
    {
        // F-TP-26-13: full issue() -> verify() round trip. The expected
        // answer is decoded from the issued PNG itself (glyph matching
        // against the service's embedded font), so the stored hash is
        // proven to belong to the code the image actually shows - a
        // hash of anything else fails verify() here.
        $challenge = $this->service->issue();
        $png = base64_decode(substr($challenge['image'], strlen('data:image/png;base64,')), true);
        $this->assertNotFalse($png);

        $code = $this->decodeRenderedCode($png);
        $this->assertSame(LocalCaptchaService::CODE_LENGTH, strlen($code));

        $stored = Cache::get(CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', $challenge['id']));
        $this->assertSame(hash('sha256', strtoupper($code)), $stored);
        $this->assertSame(LocalCaptchaService::RESULT_OK, $this->service->verify($challenge['id'], strtolower($code)));
    }

    /**
     * Decode the captcha text from PNG bytes produced by
     * LocalCaptchaService::renderPng(): rows are filter-0 RGB, glyphs
     * are the embedded 5x7 font at 4x scale with +/-3px vertical
     * jitter. Ink pixels are the saturated/dark pen colours; noise and
     * background are light greys (r=g=b, >= 140) and never count.
     */
    private function decodeRenderedCode(string $png): string
    {
        $width = unpack('N', substr($png, 16, 4))[1];
        $height = unpack('N', substr($png, 20, 4))[1];

        $idat = '';
        $pos = 8;
        while ($pos + 8 <= strlen($png)) {
            $len = unpack('N', substr($png, $pos, 4))[1];
            if (substr($png, $pos + 4, 4) === 'IDAT') {
                $idat .= substr($png, $pos + 8, $len);
            }
            $pos += 12 + $len;
        }
        $raw = gzuncompress($idat);
        $stride = $width * 3 + 1;
        $ink = function (int $x, int $y) use ($raw, $stride): bool {
            $o = $y * $stride + 1 + $x * 3;
            $r = ord($raw[$o]); $g = ord($raw[$o + 1]); $b = ord($raw[$o + 2]);
            return !($r === $g && $g === $b && $r >= 140);
        };

        $font = (new \ReflectionClass(LocalCaptchaService::class))->getConstant('FONT');
        $scale = 4;
        $glyphWidth = 5 * $scale;
        $glyphHeight = 7 * $scale;
        $spacing = 7;
        $count = LocalCaptchaService::CODE_LENGTH;
        $originX = intdiv($width - ($count * $glyphWidth + ($count - 1) * $spacing), 2);
        $originY = intdiv($height - $glyphHeight, 2);

        $code = '';
        for ($i = 0; $i < $count; $i++) {
            $baseX = $originX + $i * ($glyphWidth + $spacing);
            $best = ''; $bestScore = -1;
            foreach ($font as $char => $rows) {
                for ($dy = -3; $dy <= 3; $dy++) {
                    $score = 0;
                    foreach ($rows as $row => $line) {
                        foreach (str_split($line) as $col => $bit) {
                            $sample = $ink($baseX + $col * $scale + 2, $originY + $dy + $row * $scale + 2);
                            if ($sample === ($bit === '#')) {
                                $score++;
                            }
                        }
                    }
                    if ($score > $bestScore) {
                        $bestScore = $score; $best = $char;
                    }
                }
            }
            $this->assertGreaterThanOrEqual(28, $bestScore, "glyph {$i} must decode unambiguously");
            $code .= $best;
        }
        return $code;
    }

    public function test_code_length_gives_at_least_a_billion_combinations(): void
    {
        // F-P-21-13: 4 chars x 32 symbols (~1.05e6) was template/OCR
        // grade; the hardened length must push the space past 1e9.
        $this->assertSame(6, LocalCaptchaService::CODE_LENGTH);
        $this->assertGreaterThan(1_000_000_000, strlen(LocalCaptchaService::CHARSET) ** LocalCaptchaService::CODE_LENGTH);
    }

    public function test_render_distorts_glyph_geometry_between_renders(): void
    {
        // F-P-21-13: with the old fixed-geometry renderer the ink-pixel
        // count of a given code was identical on every render (only
        // jitter/noise moved). Per-character scale/shear must make the
        // glyph ink area itself vary from render to render.
        $counts = [];
        for ($i = 0; $i < 12; $i++) {
            $counts[] = $this->inkPixelCount($this->service->renderPng('AB3K9Z'));
        }
        $this->assertGreaterThan(100, max($counts) - min($counts));
    }

    /**
     * Count glyph-ink pixels in a rendered PNG. Ink colours are dark /
     * saturated; background and noise are greys >= 140, so a pixel is
     * ink when it is not a light grey.
     */
    private function inkPixelCount(string $png): int
    {
        $pos = 8;
        $idat = '';
        $width = $height = 0;
        while ($pos < strlen($png)) {
            $length = unpack('N', substr($png, $pos, 4))[1];
            $type = substr($png, $pos + 4, 4);
            $data = substr($png, $pos + 8, $length);
            if ($type === 'IHDR') {
                $width = unpack('N', substr($data, 0, 4))[1];
                $height = unpack('N', substr($data, 4, 4))[1];
            } elseif ($type === 'IDAT') {
                $idat .= $data;
            }
            $pos += 12 + $length;
        }
        $raw = gzuncompress($idat);
        $this->assertNotFalse($raw);
        $stride = 1 + $width * 3;
        $ink = 0;
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $offset = $y * $stride + 1 + $x * 3;
                [$r, $g, $b] = [ord($raw[$offset]), ord($raw[$offset + 1]), ord($raw[$offset + 2])];
                if (!($r === $g && $g === $b && $r >= 140)) {
                    $ink++;
                }
            }
        }
        return $ink;
    }
}
