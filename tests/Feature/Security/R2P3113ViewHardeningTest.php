<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

/**
 * R2-P3-113 (V-02 W3): esc() sink coverage on shard admin pages,
 * support-bridge fingerprint removal, clipboard feedback/fallback,
 * subscribe guards, landing redirect allowlist, error-page hardening
 * and classic/default mail template fixes.
 */
class R2P3113ViewHardeningTest extends TestCase
{
    private function src(string $rel): string
    {
        return file_get_contents(base_path($rel));
    }

    public function test_shard_exceptions_escapes_all_named_sinks(): void
    {
        $b = $this->src('resources/views/admin/shard-exceptions.blade.php');
        // F-V-02-01
        $this->assertStringContainsString("'<span class=\"badge\">' + esc(c) + '</span>'", $b);
        $this->assertStringNotContainsString("'<span class=\"badge\">' + c + '</span>'", $b);
        // F-V-02-02
        $this->assertGreaterThanOrEqual(2, substr_count($b, 'esc(e.order_status)'));
        $this->assertStringContainsString('(KIND[e.user_shard_kind] || esc(e.user_shard_kind))', $b);
        $this->assertStringContainsString('(KIND[r.shard_kind] || esc(r.shard_kind))', $b);
        $this->assertStringContainsString('(KIND[log.from_kind] || esc(log.from_kind))', $b);
        $this->assertStringContainsString('(KIND[log.to_kind] || esc(log.to_kind))', $b);
        $this->assertStringContainsString('esc(data.order.status)', $b);
        $this->assertStringContainsString('esc(data.exception.state)', $b);
        $this->assertStringNotContainsString('|| e.user_shard_kind)', $b);
        $this->assertStringNotContainsString('|| r.shard_kind)', $b);
        $this->assertStringNotContainsString('|| log.from_kind)', $b);
        $this->assertStringNotContainsString('|| log.to_kind)', $b);
        $this->assertStringNotContainsString("+ e.order_status +", $b);
    }

    public function test_shard_list_escapes_move_fields(): void
    {
        $b = $this->src('resources/views/admin/shard-list.blade.php');
        // F-V-02-03
        $this->assertStringContainsString('esc(m.from_shard_id)', $b);
        $this->assertStringContainsString('esc(m.to_shard_id)', $b);
        $this->assertStringContainsString("esc(m.prepared_at || '—')", $b);
        $this->assertStringContainsString("esc(m.committed_at || '—')", $b);
        $this->assertStringContainsString("esc(m.converged_at || '—')", $b);
        $this->assertStringNotContainsString("'<td>' + m.to_shard_id + '</td>'", $b);
    }

    public function test_support_bridge_fingerprints_removed(): void
    {
        $b = $this->src('resources/views/admin/support-bridge.blade.php');
        // F-V-02-05
        $this->assertStringNotContainsString('@suzucs_bot', $b);
        $this->assertStringNotContainsString('v1.4.57', $b);
        $this->assertStringNotContainsString('.env', $b);
        $this->assertStringNotContainsString('state.json', $b);
    }

    public function test_totp_copy_codes_has_feedback_and_fallback(): void
    {
        $b = $this->src('resources/views/admin/totp-settings.blade.php');
        // F-V-02-06
        $this->assertStringContainsString('function fallbackCopy()', $b);
        $this->assertStringContainsString('复制失败', $b);
        $this->assertStringContainsString('function () { done(fallbackCopy()); }', $b);
        $this->assertStringNotContainsString('if (navigator.clipboard && lastCodes.length)', $b);
    }

    public function test_subscribe_renders_without_reset_day_and_whitelists_status_class(): void
    {
        // F-V-02-07: no $reset_day passed -> page must still render.
        $vars = [
            'username' => 'alice', 'status' => 'active', 'data_used' => '1 GB',
            'data_limit' => '10 GB', 'expired_date' => '2027-01-01',
            'subscription_url' => 'https://example.com/s/token', 'qr_code' => 'AAAA',
        ];
        $html = view('client.subscribe', $vars)->render();
        $this->assertStringContainsString('alice', $html);
        $this->assertStringContainsString('status active', $html);
        // F-V-02-08: unknown status values fall back to the inactive style,
        // never leak into the class attribute verbatim.
        $vars['status'] = 'banned-xyz';
        $html = view('client.subscribe', $vars)->render();
        $this->assertStringContainsString('status inactive', $html);
        $this->assertStringNotContainsString('status banned-xyz', $html);
        // F-V-02-09 source: Clipboard API first, legacy path kept as fallback.
        $b = $this->src('resources/views/client/subscribe.blade.php');
        $this->assertStringContainsString('navigator.clipboard.writeText(element.value)', $b);
        $this->assertStringContainsString('function legacyCopy(element)', $b);
        $this->assertStringContainsString('@if (isset($reset_day) && $reset_day)', $b);
    }

    public function test_landing_validates_redirect_url(): void
    {
        $b = $this->src('resources/views/distribution/landing.blade.php');
        // F-V-02-10
        $this->assertStringContainsString("target.protocol !== 'https:'", $b);
        $this->assertStringContainsString('target.hostname === window.location.hostname', $b);
        $this->assertStringContainsString('window.location.href = target.href', $b);
        $this->assertStringNotContainsString('window.location.href = d.url', $b);
    }

    public function test_error_pages_never_render_exception_and_minimal_removed(): void
    {
        $b = $this->src('resources/views/errors/500.blade.php');
        // F-V-02-11 / F-V-02-12
        $this->assertStringNotContainsString('app.debug', $b);
        $this->assertStringNotContainsString('getMessage()', $b);
        $this->assertStringNotContainsString('D-P1-08', $b);
        $this->assertStringContainsString("@section('message', __('Server Error'))", $b);
        $this->assertStringContainsString("@section('code', '500')", $b);
        // F-V-02-13
        $this->assertFileDoesNotExist(base_path('resources/views/errors/minimal.blade.php'));
    }

    public function test_classic_mail_fingerprints_and_titles(): void
    {
        $dir = 'resources/views/mail/classic/';
        foreach (['mailLogin', 'notify', 'remindExpire', 'remindTraffic', 'verify'] as $name) {
            $b = $this->src($dir . $name . '.blade.php');
            // F-V-02-15/16/18/21/23
            $this->assertStringNotContainsString('schema.org/EmailMessage', $b, $name);
            $this->assertStringNotContainsString('Dear Customer', $b, $name);
            $this->assertStringContainsString('尊敬的用户', $b, $name);
        }
        // F-V-02-14
        $login = $this->src($dir . 'mailLogin.blade.php');
        $this->assertStringContainsString('<title>登录链接</title>', $login);
        $this->assertStringNotContainsString('<title>邮箱验证码</title>', $login);
        // F-V-02-19
        $expire = $this->src($dir . 'remindExpire.blade.php');
        $this->assertStringContainsString('>立即续费</a>', $expire);
        $this->assertStringNotContainsString('>登录 {{$name}}</a>', $expire);
        // F-V-02-22
        $traffic = $this->src($dir . 'remindTraffic.blade.php');
        $this->assertStringContainsString('>查看用量</a>', $traffic);
        $this->assertStringNotContainsString('>登录 {{$name}}</a>', $traffic);
        // F-V-02-24: verify mail carries no login button at all.
        $verify = $this->src($dir . 'verify.blade.php');
        $this->assertStringNotContainsString('btn-primary', $verify);
        $this->assertStringNotContainsString('登录 {{$name}}', $verify);
    }

    public function test_mail_templates_parameterized_and_total_guarded(): void
    {
        $base = ['name' => 'Suzu', 'url' => 'https://example.com/', 'link' => 'https://example.com/login',
            'content' => 'hello', 'code' => '123456'];
        // F-V-02-17: classic expiry renders the real expiry time when given.
        $html = view('mail.classic.remindExpire', $base + ['expired_at' => '2027-05-01 10:00'])->render();
        $this->assertStringContainsString('2027-05-01 10:00', $html);
        $html = view('mail.classic.remindExpire', $base)->render();
        $this->assertStringContainsString('24', $html);
        // F-V-02-20: classic traffic renders the real percent / usage.
        $html = view('mail.classic.remindTraffic', $base + ['percent' => 55, 'used' => '55 GB', 'total' => '100 GB'])->render();
        $this->assertStringContainsString('55%', $html);
        $this->assertStringContainsString('55 GB / 100 GB', $html);
        $html = view('mail.classic.remindTraffic', $base)->render();
        $this->assertStringContainsString('80%', $html);
        // F-V-02-25: default traffic renders with used only (no total) and
        // with both; the used-only render must not raise on $total.
        $html = view('mail.default.remindTraffic', $base + ['percent' => 55, 'used' => '55 GB'])->render();
        $this->assertStringContainsString('55%', $html);
        $this->assertStringNotContainsString('55 GB /', $html);
        $html = view('mail.default.remindTraffic', $base + ['percent' => 55, 'used' => '55 GB', 'total' => '100 GB'])->render();
        $this->assertStringContainsString('55 GB / 100 GB', $html);
        $def = $this->src('resources/views/mail/default/remindTraffic.blade.php');
        $this->assertSame(2, substr_count($def, 'isset($used) && isset($total)'));
        $this->assertStringNotContainsString('@isset($used)', $def);
    }
}
