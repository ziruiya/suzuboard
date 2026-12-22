<?php

namespace Tests\Feature\Admin;

use App\Providers\RouteServiceProvider;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TotpTestCase;

/**
 * BRC phase 2 frontend batch: the admin TOTP settings page must render
 * under the CURRENT secure_path with an apiBase that points at the
 * TOTP sub-batch's API group, so the page follows a secure_path rename
 * exactly like the other standalone admin pages (Batch5 pattern).
 */
class TotpSettingsPageTest extends TotpTestCase
{
    public function test_totp_settings_page_renders_with_live_api_base(): void
    {
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        admin_setting(['secure_path' => 'fe-totp-admin']);
        Route::setRoutes(new RouteCollection());
        (new RouteServiceProvider($this->app))->map();
        Route::getRoutes()->refreshNameLookups();

        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));

        $this->get('/fe-totp-admin/suzu-totp')->assertOk()
            ->assertSee('var base = "/api/v2/fe-totp-admin/totp"', false)
            ->assertSee('SUZU_ACCESS_TOKEN', false)
            ->assertSee('两步验证', false);
    }

    public function test_totp_settings_page_follows_default_secure_path(): void
    {
        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));

        $securePath = admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback()));
        $expectedBase = dirname(route('totp.setup', absolute: false));

        $this->get('/' . $securePath . '/suzu-totp')->assertOk()
            ->assertSee('var base = "' . $expectedBase . '"', false);
    }
}
