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

    public function test_totp_settings_page_shell_is_path_gated_and_its_api_rejects_guest_and_non_admin(): void
    {
        // F-TP-01-07: measured architecture (routes/web.php) — every
        // standalone admin page under the secret secure_path is served as
        // a static shell without session auth; the shell carries no token
        // value (its script only reads the SUZU_ACCESS_TOKEN key from
        // localStorage). The enforceable boundary is the TOTP API, so the
        // negative coverage belongs there: guests and non-admin users get
        // the shell but every API call they can make from it is refused.
        $securePath = admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback()));
        $apiBase = dirname(route('totp.setup', [], false));

        // Guest: shell only, no credential material, API refuses. The
        // shell must not embed any real user's access token value.
        $admin = $this->makeUser(['is_admin' => 1]);
        $this->get('/' . $securePath . '/suzu-totp')->assertOk()
            ->assertDontSee($admin->token, false);
        $this->postJson("$apiBase/setup")->assertForbidden();
        $this->postJson("$apiBase/disable", ['password' => 'password123', 'code' => '000000'])->assertForbidden();

        // Non-admin user: same shell, API still refuses.
        Sanctum::actingAs($this->makeUser(['is_admin' => 0]));
        $this->get('/' . $securePath . '/suzu-totp')->assertOk();
        $this->postJson("$apiBase/setup")->assertForbidden();
        $this->postJson("$apiBase/disable", ['password' => 'password123', 'code' => '000000'])->assertForbidden();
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
