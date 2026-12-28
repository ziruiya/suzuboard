<?php

namespace App\Services;

use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Self-hosted image captcha (AUD-001). Serves the App local
 * app_captcha_mode and, since the 2026-12-28 site-wide switch, the
 * web channel selected by captcha_type local as well.
 *
 * The challenge answer is only ever stored server-side as an
 * HMAC-SHA-256 (keyed with the app key and bound to the challenge
 * id) in the cache; the client receives an id plus a PNG data URI.
 * Challenges live for TTL_SECONDS and are single-use: any verify
 * attempt (right or wrong) consumes the challenge, so one challenge
 * buys exactly one guess.
 *
 * The production PHP runtime has no GD / imagick extension, so the
 * PNG is rasterised in pure PHP from an embedded 5x7 bitmap font and
 * encoded with zlib (gzcompress) only. The same code path therefore
 * runs identically in tests and in production.
 */
class LocalCaptchaService
{
    public const TTL_SECONDS = 300;

    /** Challenge-issuance caps enforced by the guest captcha endpoint. */
    public const CHALLENGE_GLOBAL_LIMIT = 300;
    public const CHALLENGE_IP_LIMIT = 15;

    // Site-wide local captcha spec (user directive, 2026-12-28): a
    // five-digit numeric code. This deliberately supersedes the
    // F-P-21-13 hardening (6 chars from a 32-symbol charset, ~1.07e9
    // combinations): the answer space is now 1e5, and the compensating
    // controls are the one-guess-per-challenge consumption in
    // verify(), the issuance caps enforced by the guest endpoint
    // (CHALLENGE_IP_LIMIT / CHALLENGE_GLOBAL_LIMIT per minute) and
    // the 300s TTL below, with the answer stored only as a keyed HMAC
    // (F-P-21-14). Rendered with per-character scale/shear distortion
    // - see renderPng().
    public const CODE_LENGTH = 5;

    /** Digits only, per the 2026-12-28 site-wide local captcha spec. */
    public const CHARSET = '0123456789';

    public const RESULT_OK = 'ok';
    public const RESULT_INVALID = 'invalid';
    public const RESULT_EXPIRED = 'expired';

    private const IMAGE_WIDTH = 176;
    private const IMAGE_HEIGHT = 52;
    private const GLYPH_SCALE = 4;

    /** 5x7 bitmap font, one string of 5 pixels per row, '#' = ink. */
    private const FONT = [
        '0' => ['.###.', '#...#', '#..##', '#.#.#', '##..#', '#...#', '.###.'],
        '1' => ['..#..', '.##..', '..#..', '..#..', '..#..', '..#..', '.###.'],
        '2' => ['.###.', '#...#', '....#', '...#.', '..#..', '.#...', '#####'],
        '3' => ['.###.', '#...#', '....#', '..##.', '....#', '#...#', '.###.'],
        '4' => ['...#.', '..##.', '.#.#.', '#..#.', '######', '....#', '....#'],
        '5' => ['#####', '#....', '####.', '....#', '....#', '#...#', '.###.'],
        '6' => ['..##.', '.#...', '#....', '####.', '#...#', '#...#', '.###.'],
        '7' => ['#####', '....#', '...#.', '..#..', '..#..', '..#..', '..#..'],
        '8' => ['.###.', '#...#', '#...#', '.###.', '#...#', '#...#', '.###.'],
        '9' => ['.###.', '#...#', '#...#', '.####', '....#', '...#.', '.##..'],
        'A' => ['.###.', '#...#', '#...#', '#####', '#...#', '#...#', '#...#'],
        'B' => ['####.', '#...#', '#...#', '####.', '#...#', '#...#', '####.'],
        'C' => ['.###.', '#...#', '#....', '#....', '#....', '#...#', '.###.'],
        'D' => ['####.', '#...#', '#...#', '#...#', '#...#', '#...#', '####.'],
        'E' => ['#####', '#....', '#....', '####.', '#....', '#....', '#####'],
        'F' => ['#####', '#....', '#....', '####.', '#....', '#....', '#....'],
        'G' => ['.###.', '#...#', '#....', '#.###', '#...#', '#...#', '.###.'],
        'H' => ['#...#', '#...#', '#...#', '#####', '#...#', '#...#', '#...#'],
        'J' => ['..###', '....#', '....#', '....#', '....#', '#...#', '.###.'],
        'K' => ['#...#', '#..#.', '#.#..', '##...', '#.#..', '#..#.', '#...#'],
        'L' => ['#....', '#....', '#....', '#....', '#....', '#....', '#####'],
        'M' => ['#...#', '##.##', '#.#.#', '#.#.#', '#...#', '#...#', '#...#'],
        'N' => ['#...#', '#...#', '##..#', '#.#.#', '#..##', '#...#', '#...#'],
        'P' => ['####.', '#...#', '#...#', '####.', '#....', '#....', '#....'],
        'Q' => ['.###.', '#...#', '#...#', '#...#', '#.#.#', '#..#.', '.##.#'],
        'R' => ['####.', '#...#', '#...#', '####.', '#.#..', '#..#.', '#...#'],
        'S' => ['.####', '#....', '#....', '.###.', '....#', '....#', '####.'],
        'T' => ['#####', '..#..', '..#..', '..#..', '..#..', '..#..', '..#..'],
        'U' => ['#...#', '#...#', '#...#', '#...#', '#...#', '#...#', '.###.'],
        'V' => ['#...#', '#...#', '#...#', '#...#', '#...#', '.#.#.', '..#..'],
        'W' => ['#...#', '#...#', '#...#', '#.#.#', '#.#.#', '#.#.#', '.#.#.'],
        'X' => ['#...#', '.#.#.', '..#..', '..#..', '..#..', '.#.#.', '#...#'],
        'Y' => ['#...#', '#...#', '.#.#.', '..#..', '..#..', '..#..', '..#..'],
        'Z' => ['#####', '....#', '...#.', '..#..', '.#...', '#....', '#####'],
    ];

    private const INK_COLORS = [
        [32, 32, 128],
        [128, 32, 32],
        [16, 96, 16],
        [96, 40, 144],
        [40, 40, 40],
        [16, 80, 96],
    ];

    /**
     * Issue a new challenge.
     *
     * @return array{id: string, image: string, expires_in: int}
     */
    public function issue(): array
    {
        $code = '';
        $max = strlen(self::CHARSET) - 1;
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CHARSET[random_int(0, $max)];
        }

        $id = Str::random(40);
        Cache::put(
            CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', $id),
            $this->hashAnswer($id, $code),
            self::TTL_SECONDS
        );

        return [
            'id' => $id,
            'image' => 'data:image/png;base64,' . base64_encode($this->renderPng($code)),
            'expires_in' => self::TTL_SECONDS,
        ];
    }

    /**
     * Verify an answer. Returns one of the RESULT_* constants.
     * The challenge is consumed by any attempt (one guess per challenge);
     * a missing / expired / already-used challenge reports RESULT_EXPIRED.
     */
    public function verify(string $id, string $answer): string
    {
        $key = CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', $id);
        try {
            $stored = Cache::lock('local_captcha_consume_' . hash('sha256', $id), 10)
                ->block(1, function () use ($key) {
                    $stored = Cache::get($key);
                    return is_string($stored) && Cache::forget($key) ? $stored : null;
                });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return self::RESULT_EXPIRED;
        }

        if ($stored === null) {
            return self::RESULT_EXPIRED;
        }

        return hash_equals($stored, $this->hashAnswer($id, $answer))
            ? self::RESULT_OK
            : self::RESULT_INVALID;
    }

    private function hashAnswer(string $id, string $answer): string
    {
        // F-P-21-14: the answer space is small enough that a bare
        // SHA-256 of the answer is offline-reversible from any cache
        // dump (enumerate the whole space, match hashes). Key the
        // hash with the app key and bind it to the challenge id, so
        // a leaked cache snapshot yields nothing without the key
        // and precomputed tables do not transfer across challenges.
        return hash_hmac('sha256', $id . ':' . strtoupper(trim($answer)), (string) config('app.key'));
    }

    /**
     * Rasterise the code into PNG bytes (pure PHP, no image extension).
     */
    public function renderPng(string $code): string
    {
        $width = self::IMAGE_WIDTH;
        $height = self::IMAGE_HEIGHT;
        $scale = self::GLYPH_SCALE;

        // Pixel buffer of packed RGB ints, light background.
        $bg = random_int(232, 244);
        $pixels = array_fill(0, $width * $height, ($bg << 16) | ($bg << 8) | $bg);
        $set = function (int $x, int $y, array $rgb) use (&$pixels, $width, $height): void {
            if ($x >= 0 && $x < $width && $y >= 0 && $y < $height) {
                $pixels[$y * $width + $x] = ($rgb[0] << 16) | ($rgb[1] << 8) | $rgb[2];
            }
        };

        // Noise dots (F-P-21-13: raised from 110).
        for ($i = 0; $i < 350; $i++) {
            $g = random_int(140, 200);
            $set(random_int(0, $width - 1), random_int(0, $height - 1), [$g, $g, $g]);
        }

        // Glyphs with per-character colour, jitter and distortion
        // (F-P-21-13). Each character gets its own horizontal scale
        // (3-4), vertical scale (3-5) and shear (-1..1 px per row step
        // from the middle row), so no two glyphs share one fixed
        // template geometry. Horizontal scales are budgeted against
        // the canvas: a character may only take scale 4 while the
        // remaining characters still fit at minimum scale, so the
        // whole code always fits inside the image.
        $spacing = 5;
        $chars = str_split($code);
        $minGlyphWidth = 5 * 3;
        $budget = $width - 12; // total text width incl. spacing, 6px margins + shear slack
        $transforms = [];
        $textWidth = (count($chars) - 1) * $spacing;
        foreach ($chars as $index => $char) {
            $remaining = count($chars) - $index - 1;
            $maxWidth = $budget - $textWidth - $remaining * ($minGlyphWidth + $spacing);
            $scaleX = $maxWidth >= 5 * 4 ? random_int(3, 4) : 3;
            $transforms[] = [$scaleX, random_int(3, 5), random_int(-1, 1)];
            $textWidth += 5 * $scaleX;
        }
        $originX = intdiv($width - $textWidth, 2);
        $maxGlyphHeight = 7 * 5;
        $originY = intdiv($height - $maxGlyphHeight, 2);

        $cursorX = $originX;
        foreach ($chars as $index => $char) {
            $glyph = self::FONT[$char] ?? null;
            if ($glyph === null) {
                continue;
            }
            [$scaleX, $scaleY, $shear] = $transforms[$index];
            $color = self::INK_COLORS[random_int(0, count(self::INK_COLORS) - 1)];
            $baseX = $cursorX + random_int(-2, 2);
            $baseY = $originY + intdiv($maxGlyphHeight - 7 * $scaleY, 2) + random_int(-3, 3);
            $cursorX += 5 * $scaleX + $spacing;
            foreach ($glyph as $row => $line) {
                $rowShift = $shear * (3 - $row);
                foreach (str_split($line) as $col => $bit) {
                    if ($bit !== '#') {
                        continue;
                    }
                    for ($dy = 0; $dy < $scaleY; $dy++) {
                        for ($dx = 0; $dx < $scaleX; $dx++) {
                            $set($baseX + $rowShift + $col * $scaleX + $dx, $baseY + $row * $scaleY + $dy, $color);
                        }
                    }
                }
            }
        }

        // Second noise pass over the rendered text (F-P-21-13).
        for ($i = 0; $i < 150; $i++) {
            $g = random_int(140, 200);
            $set(random_int(0, $width - 1), random_int(0, $height - 1), [$g, $g, $g]);
        }

        // Noise lines across the text (F-P-21-13: raised from 3).
        for ($i = 0; $i < 6; $i++) {
            $g = random_int(150, 190);
            $y0 = random_int(4, $height - 5);
            $y1 = random_int(4, $height - 5);
            for ($x = 0; $x < $width; $x++) {
                $y = (int) round($y0 + ($y1 - $y0) * $x / max(1, $width - 1));
                $set($x, $y, [$g, $g, $g]);
            }
        }

        // Encode as PNG (truecolour, no filtering, zlib-compressed).
        $raw = '';
        for ($y = 0; $y < $height; $y++) {
            $raw .= "\x00";
            for ($x = 0; $x < $width; $x++) {
                $rgb = $pixels[$y * $width + $x];
                $raw .= chr(($rgb >> 16) & 0xFF) . chr(($rgb >> 8) & 0xFF) . chr($rgb & 0xFF);
            }
        }

        $ihdr = pack('NN', $width, $height) . "\x08\x02\x00\x00\x00";
        return "\x89PNG\r\n\x1a\n"
            . $this->chunk('IHDR', $ihdr)
            . $this->chunk('IDAT', gzcompress($raw, 9))
            . $this->chunk('IEND', '');
    }

    private function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }
}
