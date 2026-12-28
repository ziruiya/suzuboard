<?php

use App\Services\ThemeService;
use App\Services\UpdateService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\File;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/


Route::get('/', function (Request $request) {
    if (admin_setting('app_url') && admin_setting('safe_mode_enable', 0)) {
        $requestHost = $request->getHost();
        $configHost = parse_url((string) admin_setting('app_url'), PHP_URL_HOST);
        
        if (!is_string($configHost) || $configHost === '') {
            // app_url is set but has no parseable host: comparing
            // against null would 403 every homepage request. Degrade
            // to a logged skip instead of locking the site.
            Log::warning('safe_mode host check skipped: app_url has no parseable host', ['app_url' => admin_setting('app_url')]);
        } elseif ($requestHost !== $configHost) {
            abort(403);
        }
    }

    $theme = admin_setting('frontend_theme', 'suzu');
    // F-C-02-34: the stored theme value is a single directory name.
    // Anything else (separators, dot segments, non-strings) must never
    // reach public_path('theme/' . $theme) or copyDirectory below:
    // reject it and fall back to the default theme for this request.
    // Same rule as ThemeService::assertValidThemeName().
    if (!is_string($theme) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $theme)) {
        Log::warning('Invalid frontend_theme setting, falling back to default theme', ['theme' => $theme]);
        $theme = 'suzu';
    }
    $themeService = new ThemeService();

    try {
        if (!$themeService->exists($theme)) {
            // F-C-02-33: this is an unauthenticated request. Fall back
            // to the default theme for THIS request only: persisting
            // the fallback via admin_setting() or ThemeService::switch()
            // (which also writes current_theme) would let anonymous
            // traffic mutate global configuration and copy directories.
            // The public/ copy block below still initializes the
            // fallback theme's assets for rendering.
            if ($theme !== 'suzu') {
                Log::warning('Theme not found, falling back to default theme for this request', ['theme' => $theme]);
                $theme = 'suzu';
            }
        }

        if (!$themeService->getThemeViewPath($theme)) {
            throw new Exception('主题视图文件不存在');
        }

        $publicThemePath = public_path('theme/' . $theme);
        if (!File::exists($publicThemePath)) {
            $themePath = $themeService->getThemePath($theme);
            if (!$themePath || !File::copyDirectory($themePath, $publicThemePath)) {
                throw new Exception('主题初始化失败');
            }
            Log::info('Theme initialized in public directory', ['theme' => $theme]);
        }

        // BRC Phase 1 (spec A4-1/A4-2): the dashboard logo and the
        // runtime-config version come from the ops registry; on any
        // registry failure fall back to the synced admin_setting values.
        $opsLogo = admin_setting('logo');
        $opsVersion = null;
        try {
            $ops = app(\App\Services\OpsRegistryService::class);
            $opsLogo = $ops->logoUrl();
            $opsVersion = $ops->getVersion();
        } catch (\Throwable $e) {
            Log::error('[ops-registry] dashboard render fallback to admin_setting', ['error' => $e->getMessage()]);
        }

        $renderParams = [
            'title' => admin_setting('app_name', 'Suzu'),
            'theme' => $theme,
            // The public homepage must not leak the exact application
            // version to unauthenticated visitors (passive fingerprint).
            'version' => '',
            'description' => admin_setting('app_description', ''),
            'logo' => $opsLogo,
            'ops_registry_version' => $opsVersion,
            'theme_config' => $themeService->getConfig($theme)
        ];
        return view('theme::' . $theme . '.dashboard', $renderParams);
    } catch (\Throwable $e) {
        Log::error('Theme rendering failed', [
            'theme' => $theme,
            'error' => $e->getMessage()
        ]);
        abort(500, '主题加载失败');
    }
});

// Legacy admin entry route: the secure_path segment predates the
// current admin routing and is kept so existing admin bookmarks and
// menu links keep working.
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())), function () {
    return view('admin', [
        'title' => admin_setting('app_name', 'Suzu'),
        'theme_sidebar' => admin_setting('frontend_theme_sidebar', 'light'),
        'theme_header' => admin_setting('frontend_theme_header', 'dark'),
        'theme_color' => admin_setting('frontend_theme_color', 'default'),
        'background_url' => admin_setting('frontend_background_url'),
        'version' => app(UpdateService::class)->getCurrentVersion(),
        'logo' => admin_setting('logo'),
        'secure_path' => admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback()))
    ]);
});

// SB-ENT-INV-01: enterprise inventory admin page (data via the V2 admin API)
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-enterprise', function () {
    return view('admin.enterprise-inventory', [
        'title' => admin_setting('app_name', 'Suzu'),
        'apiBase' => dirname(route('suzu.enterprise.purposes', absolute: false)),
    ]);
});

// SB-RELAY-01: relay management admin page (中转管理, data via the V2 admin API)
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-relay', function () {
    return view('admin.relay-management', [
        'title' => admin_setting('app_name', 'Suzu'),
        'apiBase' => dirname(route('suzu.relay.machines', absolute: false)),
        'roleUrl' => route('admin.machine.set-role', absolute: false),
    ]);
});

// Business plans batch 3: dedicated-VPS 待处理订单 admin page (data via the V2 admin API)
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-machine-orders', function () {
    return view('admin.machine-fulfillment', [
        'title' => admin_setting('app_name', 'Suzu'),
        'apiBase' => dirname(route('suzu.machine-fulfillment.queue', absolute: false)),
        // F-P-06-33 convergence batch: the page fetches the install
        // command through the gated reveal channel, not the show payload.
        'revealInstallUrl' => route('admin.machine.reveal-install-command', absolute: false),
        'redeemRevealUrl' => route('admin.machine.redeem-reveal', absolute: false),
    ]);
});

// Shard B4: 组别管理 admin pages (list / detail / exception queue;
// data via the V2 admin API group suzu/shard)
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-shards', function () {
    return view('admin.shard-list', [
        'title' => admin_setting('app_name', 'Suzu'),
        'apiBase' => dirname(route('suzu.shard.list', absolute: false)),
    ]);
});

Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-shards/{id}', function ($id) {
    return view('admin.shard-detail', [
        'title' => admin_setting('app_name', 'Suzu'),
        'apiBase' => dirname(route('suzu.shard.list', absolute: false)),
        'shardId' => (int) $id,
    ]);
})->where('id', '[0-9]+');

Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-shard-exceptions', function () {
    return view('admin.shard-exceptions', [
        'title' => admin_setting('app_name', 'Suzu'),
        'apiBase' => dirname(route('suzu.shard.list', absolute: false)),
    ]);
});

// 线路健康 admin page (SB-AUTOHEAL shadow overview + SB-LOG LOG-0 probes;
// data via the V2 admin API: suzu/autoheal/overview + suzu/health/activity)
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-health', function () {
    return view('admin.line-health', [
        'title' => admin_setting('app_name', 'Suzu'),
        'apiBase' => dirname(route('suzu.health.activity', absolute: false)),
        'overviewBase' => dirname(route('suzu.autoheal.overview', absolute: false)),
    ]);
});

// Support bridge settings (v1.4.57): floating-widget <-> Telegram bot
// (@suzucs_bot) bridge credentials, stored via the V2 admin config API
// (group "support_bridge"); the bridge process reads them from v2_settings.
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-support', function () {
    $sp = admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback()));
    return view('admin.support-bridge', [
        'title' => admin_setting('app_name', 'Suzu'),
        'apiBase' => '/api/v2/' . $sp . '/config',
    ]);
});

// BRC phase 2 frontend: admin TOTP (two-factor) settings page. Data via
// the V2 admin TOTP API of the phase-2 TOTP sub-batch (totp.* routes);
// apiBase derives from the named setup route so a secure_path rename is
// followed automatically (same pattern as the LOG-3 workbench below).
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-totp', function () {
    return view('admin.totp-settings', [
        'title' => admin_setting('app_name', 'Suzu'),
        'apiBase' => dirname(route('totp.setup', absolute: false)),
    ]);
});

// LOG-3C: restricted destination investigation workbench (L1/L2/L3, freeze, adjudication, rules).
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-log3-investigation', function () {
    return view('admin.log3-investigation', [
        'title' => admin_setting('app_name', 'Suzu'),
        'apiBase' => dirname(route('log3.entry-mappings', absolute: false)),
    ]);
});

// BrowseLog (LOG-3 lite): daily per-user browsing records, server-rendered.
// The controller runs the shared LOG-3 investigation gate per query.
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-browse-log', [\App\Http\Controllers\V2\Admin\Log3BrowseController::class, 'index']);

// FIX3 (was FIX-D1): native distribution (landing) page. The landing
// page shows nothing but one neutral button; the issuance endpoint
// pins the visitor by vid cookie and returns exactly one assigned
// name. The admin status page lives under the secure path like the
// other server-rendered suzu admin pages, but follows the shell-page
// pattern of those pages (e.g. suzu-health): the web route renders
// only the blade shell and carries NO pool name data, so it is NOT
// gated by the 'admin' middleware — that middleware only accepts a
// Sanctum Bearer token in the Authorization header, which a browser
// full-page navigation cannot supply from localStorage, so guarding
// the page itself made real admin sessions get 403 on menu click.
// The name data is served only by the JSON endpoint in the V2
// AdminRoute group (suzu/distribution/status, route name
// suzu.distribution.status), guarded there by ['admin', 'log'];
// the shell's JS fetches it with the admin token header. Name lists
// must never be rendered into the shell HTML.
// The public /go and /api/current-name routes below intentionally
// stay unauthenticated (visitor surface).
Route::get('/go', [\App\Http\Controllers\DistributionController::class, 'landing'])->middleware('throttle:60,1');
Route::get('/api/current-name', [\App\Http\Controllers\DistributionController::class, 'currentName'])->middleware('throttle:60,1');

Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-distribution', [\App\Http\Controllers\V2\Admin\DistributionStatusController::class, 'index']);

Route::get('/' . (admin_setting('subscribe_path', 's')) . '/{token}', [\App\Http\Controllers\V1\Client\ClientController::class, 'subscribe'])
    ->middleware('client')
    ->name('client.subscribe');