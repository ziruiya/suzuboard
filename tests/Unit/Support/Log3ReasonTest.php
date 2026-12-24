<?php

namespace Tests\Unit\Support;

use App\Support\Log3Reason;
use Tests\TestCase;

class Log3ReasonTest extends TestCase
{
    public function test_percent_encoded_chinese_reason_is_decoded(): void
    {
        $reason = '确认入口封禁事件';
        $this->assertSame($reason, Log3Reason::decodeFromHeader(rawurlencode($reason)));
    }

    public function test_plain_ascii_reason_passes_through(): void
    {
        $this->assertSame('confirm entry ban', Log3Reason::decodeFromHeader('confirm entry ban'));
    }

    public function test_malformed_percent_sequence_is_left_verbatim(): void
    {
        $this->assertSame('100% sure', Log3Reason::decodeFromHeader('100% sure'));
    }

    public function test_null_passes_through(): void
    {
        $this->assertNull(Log3Reason::decodeFromHeader(null));
    }

    public function test_malformed_percent_sequences_beyond_a_space_are_left_verbatim(): void
    {
        // F-TP-26-30: non-hex escapes make the whole value legacy plain
        // text - it must come back byte-for-byte, never half-decoded.
        $this->assertSame('50%ZZ off', Log3Reason::decodeFromHeader('50%ZZ off'));
        $this->assertSame('%ZZ', Log3Reason::decodeFromHeader('%ZZ'));
    }

    public function test_truncated_multibyte_sequence_decodes_to_raw_bytes_without_error(): void
    {
        // F-TP-26-30: '%E4%B8' is well-formed percent-encoding of a
        // truncated UTF-8 sequence; the codec returns the raw bytes
        // instead of throwing or substituting replacement characters.
        $this->assertSame("\xE4\xB8", Log3Reason::decodeFromHeader('%E4%B8'));
    }

    public function test_double_encoded_percent_decodes_exactly_once(): void
    {
        // F-TP-26-30: '%2525' is the encoding of the literal '%25';
        // one decode pass must yield '%25', not '%'.
        $this->assertSame('%25', Log3Reason::decodeFromHeader('%2525'));
        $this->assertSame('100% sure', Log3Reason::decodeFromHeader(rawurlencode('100% sure')));
    }

    public function test_workbench_blade_percent_encodes_the_reason_header(): void
    {
        // F-TP-26-29: assert on the RENDERED workbench page (the blade
        // is compiled and executed), not on the raw template source -
        // a template that no longer compiles or no longer emits the
        // header construction fails here.
        $html = view('admin.log3-investigation', [
            'title' => 'Suzu',
            'apiBase' => '/api/v1/admin',
        ])->render();

        $this->assertStringContainsString("'X-Log3-Reason': encodeURIComponent(reason())", $html);
        // And the codec is the exact inverse of what the page sends:
        // a Chinese reason survives encode -> decode unchanged.
        $reason = '确认入口封禁事件';
        $this->assertSame($reason, Log3Reason::decodeFromHeader(rawurlencode($reason)));
    }
}
