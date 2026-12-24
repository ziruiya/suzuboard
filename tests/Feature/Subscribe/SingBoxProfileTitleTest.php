<?php

namespace Tests\Feature\Subscribe;

use App\Protocols\SingBox;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Relay\RelayTestCase;

/**
 * B batch (de-brand): the app-layer SingBox profile-title is the last
 * resort value behind the edge layer's per-entrance title. It must stay
 * pinned to the neutral functional name and must NOT follow the app_name
 * site-identity setting, so a site rename can never leak into
 * subscription metadata (previously it emitted base64(app_name), which
 * surfaced the burned brand whenever the edge hide layer was bypassed).
 */
class SingBoxProfileTitleTest extends RelayTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
    }

    public function test_profile_title_ignores_app_name_setting(): void
    {
        foreach (['品牌站名 BrandSite', '任意站名 Example'] as $siteName) {
            admin_setting(['app_name' => $siteName]);
            $this->assertSame($siteName, admin_setting('app_name'));

            $header = $this->generate()->headers->get('profile-title');

            $this->assertSame('base64:' . base64_encode('用户中心'), $header);
            $this->assertSame('用户中心', base64_decode(substr($header, 7), true));
        }
    }

    public function test_profile_title_without_app_name_setting(): void
    {
        // Pin the premise this case is named after: clear any value a
        // previous case in the same process may have left in the
        // settings snapshot, and prove the setting is actually absent
        // before generating.
        admin_setting(['app_name' => null]);
        $this->assertEmpty(admin_setting('app_name'));

        $header = $this->generate()->headers->get('profile-title');

        $this->assertSame('base64:' . base64_encode('用户中心'), $header);
    }

    private function generate(): \Illuminate\Http\JsonResponse
    {
        $user = ['uuid' => 'test-uuid', 'u' => 0, 'd' => 0, 'transfer_enable' => 0, 'expired_at' => null];

        return (new SingBox($user, []))->handle();
    }
}
