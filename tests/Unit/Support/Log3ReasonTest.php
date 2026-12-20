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

    public function test_workbench_blade_percent_encodes_the_reason_header(): void
    {
        $blade = file_get_contents(base_path('resources/views/admin/log3-investigation.blade.php'));
        $this->assertStringContainsString("'X-Log3-Reason': encodeURIComponent(reason())", $blade);
    }
}
