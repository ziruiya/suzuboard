<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

/**
 * R2-P2-101 (V-01): admin blade pages must not splice API fields into
 * innerHTML without esc(), and destructive machine-fulfillment actions
 * must pass a real confirm() gate instead of relying on the confirm:true
 * flag that post() attaches automatically.
 *
 *  - F-V-01-08 enterprise-inventory: l.server_id / l.kit_id / l.buyer.id /
 *    l.order_id / k.id / k.current_user_id / k.current_order_id /
 *    k.health_fail_count / a.id were raw innerHTML sinks.
 *  - F-V-01-18 machine-fulfillment: start-purchase / mark-blocked /
 *    retry-verify / suspend / resume fired post() (confirm:true) with no
 *    confirm() dialog at all.
 *  - F-V-01-26 shard-detail: c.count / s.id / m.id / m.server_count /
 *    summary counters / audit-log shard ids, order_id and the KIND
 *    fallback (raw from_kind/to_kind on map miss) were raw sinks;
 *    depsText() concatenated d.type/d.id/d.label/d.detail unescaped and
 *    relied on callers wrapping the whole string in esc().
 *
 * The pages render their rows in inline JS, so the discriminating
 * evidence is (a) source contracts on the exact sink expressions and
 * (b) a Node probe that extracts the real esc()/depsText() functions
 * from the shipped blades and runs attack payloads through them.
 */
class R2P2101AdminBladeEscapingTest extends TestCase
{
    private function bladeSrc(string $name): string
    {
        return file_get_contents(resource_path('views/admin/' . $name));
    }

    public function test_enterprise_inventory_escapes_every_listed_sink(): void
    {
        $src = $this->bladeSrc('enterprise-inventory.blade.php');

        foreach ([
            'esc(l.server_id)', 'esc(l.kit_id)', 'esc(l.buyer.id)', 'esc(l.order_id)',
            'esc(k.id)', 'esc(k.current_user_id)', 'esc(k.current_order_id', 'esc(k.health_fail_count)',
            'esc(a.id)',
        ] as $needle) {
            $this->assertStringContainsString($needle, $src, "missing escaped sink: {$needle}");
        }

        foreach ([
            "#' + l.server_id + '",
            "套件 #' + l.kit_id",
            "用户 ' + l.buyer.id + '</span>'",
            "(l.order_id || '",
            'data-id="\' + k.id',
            "'用户 ' + k.current_user_id",
            '+ k.health_fail_count +',
            'data-id="\' + a.id',
            "<td>#' + k.id",
        ] as $raw) {
            $this->assertStringNotContainsString($raw, $src, "raw unescaped sink remains: {$raw}");
        }
    }

    public function test_shard_detail_escapes_every_listed_sink(): void
    {
        $src = $this->bladeSrc('shard-detail.blade.php');

        foreach ([
            'esc(c.count)', 'esc(s.id)', 'esc(m.id)', 'esc(m.server_count)',
            'esc(s.capacity)', 'esc(s.effective_paid)', 'esc(s.occupancy)',
            'esc(s.attributed_users)', 'esc(s.open_exceptions)',
            'esc(log.from_shard_id)', 'esc(log.to_shard_id)',
            'esc(KIND[log.from_kind] || log.from_kind)', 'esc(KIND[log.to_kind] || log.to_kind)',
            "esc(log.order_id || '—')",
            'esc(d.type)', 'esc(d.id)', 'esc(d.label)', 'esc(d.detail)',
        ] as $needle) {
            $this->assertStringContainsString($needle, $src, "missing escaped sink: {$needle}");
        }

        foreach ([
            'data-unassign-server="\' + s.id',
            'data-assign-server="\' + s.id',
            'data-unassign-machine="\' + m.id',
            'data-assign-machine="\' + m.id',
            'data-carries="\' + m.id',
            "'<tr><td>' + s.id",
            "'<tr><td>' + m.id",
            '+ m.server_count +',
            '+ log.from_shard_id)',
            '+ log.to_shard_id)',
            "'/' + (KIND[log.from_kind]",
            "'/' + (KIND[log.to_kind]",
            "'<td>' + (log.order_id",
            "return d.type + '#' + d.id",
            // depsText() now escapes internally; callers must not double-escape it.
            'esc(depsText(',
        ] as $raw) {
            $this->assertStringNotContainsString($raw, $src, "raw unescaped sink remains: {$raw}");
        }
    }

    public function test_machine_fulfillment_five_actions_require_real_confirm_dialog(): void
    {
        $src = $this->bladeSrc('machine-fulfillment.blade.php');

        // post() still attaches the confirm:true server-contract flag.
        $this->assertStringContainsString('Object.assign({ confirm: true }', $src);

        foreach ([
            'btn-purchase' => '/start-purchase',
            'btn-blocked' => '/mark-blocked',
            'btn-verify' => '/retry-verify',
            'btn-suspend' => '/suspend',
            'btn-resume' => '/resume',
        ] as $btn => $path) {
            $pos = strpos($src, "getElementById('{$btn}')");
            $this->assertNotFalse($pos, "handler missing for {$btn}");
            $segment = substr($src, $pos, 500);
            $confirmAt = strpos($segment, 'confirm(');
            $actAt = strpos($segment, "act('{$path}'");
            $this->assertNotFalse($confirmAt, "{$btn} has no confirm() gate");
            $this->assertNotFalse($actAt, "{$btn} no longer calls {$path}");
            $this->assertLessThan($actAt, $confirmAt, "{$btn}: confirm() must precede act('{$path}')");
            $this->assertStringContainsString('return', substr($segment, 0, $actAt), "{$btn}: declining the dialog must abort the action");
        }

        // mark-blocked: cancelling the note prompt must abort, not submit an empty note.
        $pos = strpos($src, "getElementById('btn-blocked')");
        $segment = substr($src, $pos, 500);
        $this->assertStringContainsString('if (note === null) return;', $segment);
    }

    public function test_extracted_esc_and_deps_text_neutralize_payloads_in_node(): void
    {
        $node = null;
        foreach (['/usr/local/bin/node', '/opt/homebrew/bin/node', 'node'] as $candidate) {
            $which = shell_exec('command -v ' . escapeshellarg($candidate) . ' 2>/dev/null');
            if (is_string($which) && trim($which) !== '') {
                $node = trim($which);
                break;
            }
            if (is_executable($candidate)) {
                $node = $candidate;
                break;
            }
        }
        if ($node === null) {
            $this->markTestSkipped('node binary not available for JS probe');
        }

        $extract = function (string $src, string $pattern): string {
            $this->assertMatchesRegularExpression($pattern, $src);
            preg_match($pattern, $src, $m);
            return $m[0];
        };

        $scripts = [];
        foreach (['enterprise-inventory.blade.php', 'machine-fulfillment.blade.php', 'shard-detail.blade.php'] as $file) {
            $src = $this->bladeSrc($file);
            $scripts[$file] = $extract($src, '/function esc\(s\) \{[^\n]*\}/');
        }
        $shard = $this->bladeSrc('shard-detail.blade.php');
        $deps = $extract($shard, '/function depsText\(deps\) \{\n[^\n]*\n\s*\}/');

        $js = $scripts['shard-detail.blade.php'] . "\n" . $deps . "\n" . <<<'JS'
const payload = '"><img src=x onerror=alert(1)>&';
const out = esc(payload);
if (out.includes('<') || out.includes('>') || out.includes('"')) { console.error('ESC-FAIL ' + out); process.exit(1); }
if (out !== '&quot;&gt;&lt;img src=x onerror=alert(1)&gt;&amp;') { console.error('ESC-MISMATCH ' + out); process.exit(1); }
const dep = depsText([{ type: 'x', id: '1', label: payload, detail: 'a&b' }]);
if (dep.includes('<img') || dep.includes('"')) { console.error('DEPS-FAIL ' + dep); process.exit(1); }
if (dep.includes('&amp;amp;')) { console.error('DEPS-DOUBLE-ESC ' + dep); process.exit(1); }
if (!dep.includes('&lt;img')) { console.error('DEPS-NOT-ESCAPED ' + dep); process.exit(1); }
console.log('PROBE-OK');
JS;

        $tmp = tempnam(sys_get_temp_dir(), 'r2p2101-probe-') . '.js';
        file_put_contents($tmp, $js);
        $output = shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($tmp) . ' 2>&1');
        @unlink($tmp);
        $this->assertIsString($output);
        $this->assertStringContainsString('PROBE-OK', $output, 'node probe failed: ' . $output);

        // The other two pages share the identical esc() implementation line.
        $this->assertSame($scripts['enterprise-inventory.blade.php'], $scripts['shard-detail.blade.php']);
        $this->assertSame($scripts['machine-fulfillment.blade.php'], $scripts['shard-detail.blade.php']);
    }
}
