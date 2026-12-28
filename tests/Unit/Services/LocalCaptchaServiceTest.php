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
        // format; here the challenge comes from issue() itself.
        // R6 (098 x 065 combination): the code is recovered from the
        // issued PNG, not from the stored hash - since F-P-21-14 the
        // stored value is an HMAC keyed with the app key and bound to
        // the challenge id over a 6-char code, so it is deliberately
        // not reversible from a cache snapshot; the rendered image is
        // the only place the code exists outside the service.
        // C1: the recovery runs through
        // issueChallengeWithProvenImageCode() - same recovery, but
        // the decoded code is HMAC-proven before use, so this round
        // trip no longer rides on the template decoder winning its
        // per-code bet against the hardened renderer.
        [$challenge, $code] = $this->issueChallengeWithProvenImageCode();
        $stored = Cache::get(CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', $challenge['id']));
        $this->assertIsString($stored);
        $this->assertSame(LocalCaptchaService::CODE_LENGTH, strlen($code), 'issued challenge code must be recoverable from its rendered image');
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
        // C1 (rereview verdict): the template decoder is probabilistic
        // against the F-P-21-13 hardened renderer - the rereview probe
        // measured 21 of 60 known codes misread - so a bare decode
        // made this test a coin flip. The challenge below comes from
        // issueChallengeWithProvenImageCode(): the decode is accepted
        // only when it reproduces the stored HMAC, so the round trip
        // asserted here is deterministic at full proposition strength.
        [$challenge, $code] = $this->issueChallengeWithProvenImageCode();
        $this->assertSame(LocalCaptchaService::CODE_LENGTH, strlen($code));

        $stored = Cache::get(CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', $challenge['id']));
        // R6: F-P-21-14 storage form - HMAC keyed with the app key and
        // bound to the challenge id (the formula seedChallenge() above
        // already uses); a bare sha256 of the code is offline-reversible
        // and is exactly what the merged service refuses to store.
        $this->assertSame(
            hash_hmac('sha256', $challenge['id'] . ':' . strtoupper($code), (string) config('app.key')),
            $stored
        );
        $this->assertSame(LocalCaptchaService::RESULT_OK, $this->service->verify($challenge['id'], strtolower($code)));
    }

    /**
     * Issue a challenge and recover the code rendered in its image,
     * with the recovery proven correct before it is used.
     * decodeRenderedCode() is a template matcher running against a
     * renderer that was deliberately hardened against template
     * decoding (F-P-21-13); the rereview probe measured it misreading
     * at least one glyph on 21 of 60 known codes. A misread code can
     * never reproduce the stored HMAC, so the stored value serves as
     * a ground-truth oracle: re-issue a fresh challenge until the
     * decoded code reproduces it. The bound is 10 attempts - a fully
     * correct decode is the ~65% case, so ten consecutive misses have
     * probability on the order of 0.35^10. The returned code is
     * therefore known with certainty, and callers assert the full
     * issue() -> verify() round trip on it unchanged.
     */
    private function issueChallengeWithProvenImageCode(): array
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $challenge = $this->service->issue();
            $png = base64_decode(substr($challenge['image'], strlen('data:image/png;base64,')), true);
            if ($png === false) {
                continue;
            }
            try {
                $code = $this->decodeRenderedCode($png);
            } catch (\Throwable $ignored) {
                // A glyph fell below the decoder's own ambiguity
                // floor: this challenge yields no proven code.
                continue;
            }
            if (strlen($code) !== LocalCaptchaService::CODE_LENGTH) {
                continue;
            }
            $stored = Cache::get(CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', $challenge['id']));
            if ($stored === hash_hmac('sha256', $challenge['id'] . ':' . strtoupper($code), (string) config('app.key'))) {
                return [$challenge, $code];
            }
        }
        $this->fail('no provable image code within 10 issued challenges');
    }

    /**
     * Decode the captcha text from PNG bytes produced by
     * LocalCaptchaService::renderPng(). R6 rewrite for the merged
     * renderer (F-P-21-13): glyphs no longer share one fixed geometry -
     * each character carries its own horizontal scale (3-4), vertical
     * scale (3-5) and shear (-1..1 px per row step from the middle
     * row), with +/-2px horizontal and +/-3px vertical jitter, so the
     * decoder searches the renderer's own parameter space per glyph
     * and keeps the best template match. Ink pixels are the
     * saturated/dark pen colours; noise and background are light greys
     * (r=g=b, >= 140) and never count.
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
        $ink = function (int $x, int $y) use ($raw, $stride, $width, $height): bool {
            if ($x < 0 || $y < 0 || $x >= $width || $y >= $height) {
                return false;
            }
            $o = $y * $stride + 1 + $x * 3;
            $r = ord($raw[$o]); $g = ord($raw[$o + 1]); $b = ord($raw[$o + 2]);
            return !($r === $g && $g === $b && $r >= 140);
        };

        $font = (new \ReflectionClass(LocalCaptchaService::class))->getConstant('FONT');
        $count = LocalCaptchaService::CODE_LENGTH;
        $spacing = 5;

        $code = '';
        $prevBaseX = null;
        $prevScaleX = 4;
        for ($i = 0; $i < $count; $i++) {
            // The renderer advances its cursor by 5*scaleX + spacing per
            // glyph and jitters each glyph's base by +/-2px; the first
            // glyph starts at the centred-text origin (unknown until the
            // per-glyph scales are chosen), so it gets a wide window.
            $baseXCandidates = [];
            if ($prevBaseX === null) {
                for ($x = 10; $x <= 36; $x++) {
                    $baseXCandidates[] = $x;
                }
            } else {
                $expected = $prevBaseX + 5 * $prevScaleX + $spacing;
                for ($x = $expected - 4; $x <= $expected + 4; $x++) {
                    $baseXCandidates[] = $x;
                }
            }
            $best = ''; $bestScore = -1; $bestBaseX = 0; $bestScaleX = 4;
            foreach ($font as $char => $rows) {
                foreach ([3, 4] as $scaleX) {
                    foreach ([3, 4, 5] as $scaleY) {
                        foreach ([-1, 0, 1] as $shear) {
                            foreach ($baseXCandidates as $baseX) {
                                for ($baseY = 5; $baseY <= 18; $baseY++) {
                                    $score = 0;
                                    foreach ($rows as $row => $line) {
                                        $shift = $shear * (3 - $row);
                                        foreach (str_split($line) as $col => $bit) {
                                            $sample = $ink(
                                                $baseX + $shift + $col * $scaleX + intdiv($scaleX, 2),
                                                $baseY + $row * $scaleY + intdiv($scaleY, 2)
                                            );
                                            if ($sample === ($bit === '#')) {
                                                $score++;
                                            }
                                        }
                                    }
                                    if ($score > $bestScore) {
                                        $bestScore = $score; $best = $char;
                                        $bestBaseX = $baseX; $bestScaleX = $scaleX;
                                    }
                                }
                            }
                        }
                    }
                }
            }
            $this->assertGreaterThanOrEqual(30, $bestScore, "glyph {$i} must decode unambiguously");
            $code .= $best;
            $prevBaseX = $bestBaseX;
            $prevScaleX = $bestScaleX;
        }
        return $code;
    }

    public function test_code_spec_is_five_numeric_digits_per_user_directive(): void
    {
        // 2026-12-28 user directive (site-wide local captcha switch):
        // the code is a five-digit number. This supersedes the
        // F-P-21-13 space requirement (>1e9): the space is 1e5 by
        // design now, and the compensating controls are pinned by the
        // neighbouring tests - one guess per challenge (any attempt
        // consumes it), keyed-HMAC storage, 300s TTL - plus the guest
        // endpoint issuance caps (IP 15/min, global 300/min) pinned
        // in LocalCaptchaFlowTest.
        $this->assertSame(5, LocalCaptchaService::CODE_LENGTH);
        $this->assertSame("0123456789", LocalCaptchaService::CHARSET);
        $this->assertSame(100_000, strlen(LocalCaptchaService::CHARSET) ** LocalCaptchaService::CODE_LENGTH);
    }

    public function test_issued_codes_are_always_five_digits(): void
    {
        // Recover issued codes through the keyed-hash oracle (the
        // stored HMAC proves the code; the image is never decoded
        // here) and pin their shape.
        for ($i = 0; $i < 3; $i++) {
            $challenge = $this->service->issue();
            $stored = Cache::get(CacheKey::get("LOCAL_CAPTCHA_CHALLENGE", $challenge["id"]));
            $found = null;
            for ($n = 0; $n < 100000; $n++) {
                $candidate = str_pad((string) $n, 5, "0", STR_PAD_LEFT);
                if (hash_equals((string) $stored, hash_hmac("sha256", $challenge["id"] . ":" . $candidate, (string) config("app.key")))) {
                    $found = $candidate;
                    break;
                }
            }
            $this->assertNotNull($found, "issued code must be recoverable from the keyed hash by enumeration");
            $this->assertMatchesRegularExpression("/\A\d{5}\z/", $found);
        }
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
