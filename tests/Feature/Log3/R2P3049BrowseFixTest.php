<?php

namespace Tests\Feature\Log3;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * R2-P3-049 (P-06 singles): Log3Browse F-P-06-16 (user LIKE escaping)
 * and F-P-06-17 (timeline truncated exactness).
 */
class R2P3049BrowseFixTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;
    private User $watcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-12-11T12:00:00Z');
        $this->travelTo($this->now);
        config(['cache.default' => 'array']);

        $admin = User::forceCreate([
            'uuid' => 'r3049-browse-admin', 'token' => 'r3049-browse-admin-token',
            'email' => 'r3049-browse-admin@example.test', 'password' => 'x', 'is_admin' => 1,
        ]);
        Sanctum::actingAs($admin);
        DB::table('v2_settings')->updateOrInsert(
            ['name' => 'log3_investigation_admin_ids'],
            ['value' => (string) $admin->id],
        );
        $this->watcher = User::forceCreate([
            'uuid' => 'r3049-watcher', 'token' => 'r3049-watcher-token',
            'email' => 'watcher@example.test', 'password' => 'x', 'is_admin' => 0,
        ]);
    }

    private function pageUrl(): string
    {
        return '/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-browse-log';
    }

    private function fact(int $userId, int $hourTs, int $destId, int $firstOff = 10): void
    {
        DB::table('browse_facts')->insert([
            'user_id' => $userId, 'hour_ts' => $hourTs, 'dest_id' => $destId,
            'first_off' => $firstOff, 'last_off' => $firstOff + 10,
        ]);
    }

    // F-P-06-16: a bare % must not act as a match-all email filter.
    public function test_percent_user_filter_matches_nobody(): void
    {
        $destId = (int) DB::table('browse_dests')->insertGetId(['dest' => 'video.example', 'kind' => 0]);
        $hour = CarbonImmutable::parse('2026-12-11T01:00:00Z')->timestamp;
        $this->fact($this->watcher->id, $hour, $destId);

        $response = $this->get($this->pageUrl() . '?submitted=1&reason=check&from=2026-12-11&to=2026-12-11&user=' . urlencode('%'));
        $response->assertOk();
        $errors = $response->viewData('errors');
        $this->assertArrayHasKey('user', $errors, 'a bare % user filter must not resolve to real users');
    }

    public function test_plain_substring_user_filter_still_matches(): void
    {
        $destId = (int) DB::table('browse_dests')->insertGetId(['dest' => 'video.example', 'kind' => 0]);
        $hour = CarbonImmutable::parse('2026-12-11T01:00:00Z')->timestamp;
        $this->fact($this->watcher->id, $hour, $destId);

        $response = $this->get($this->pageUrl() . '?submitted=1&reason=check&from=2026-12-11&to=2026-12-11&user=watcher');
        $response->assertOk();
        $result = $response->viewData('result');
        $this->assertSame('timeline', $result['mode']);
    }

    // F-P-06-17: exactly TIMELINE_LIMIT rows is not truncation.
    public function test_timeline_truncated_flag_is_exact_at_the_limit(): void
    {
        $hour = CarbonImmutable::parse('2026-12-11T01:00:00Z')->timestamp;
        $destIds = [];
        for ($i = 0; $i < 250; $i++) {
            $destIds[] = (int) DB::table('browse_dests')->insertGetId(['dest' => 'd' . $i . '.example', 'kind' => 0]);
        }
        $rows = [];
        foreach ([0, 3600, 7200, 10800] as $offset) {
            foreach ($destIds as $destId) {
                $rows[] = [
                    'user_id' => $this->watcher->id, 'hour_ts' => $hour + $offset,
                    'dest_id' => $destId, 'first_off' => 10, 'last_off' => 20,
                ];
            }
        }
        foreach (array_chunk($rows, 250) as $chunk) {
            DB::table('browse_facts')->insert($chunk);
        }
        $this->assertSame(1000, DB::table('browse_facts')->count());

        $url = $this->pageUrl() . '?submitted=1&reason=check&from=2026-12-11&to=2026-12-11&user=' . $this->watcher->id;
        $response = $this->get($url);
        $response->assertOk();
        $this->assertFalse($response->viewData('result')['truncated'],
            'exactly 1000 rows must not be reported as truncated');

        $extraDest = (int) DB::table('browse_dests')->insertGetId(['dest' => 'extra.example', 'kind' => 0]);
        $this->fact($this->watcher->id, $hour, $extraDest);
        $response = $this->get($url);
        $response->assertOk();
        $this->assertTrue($response->viewData('result')['truncated'],
            '1001 rows must be reported as truncated');
    }
}
