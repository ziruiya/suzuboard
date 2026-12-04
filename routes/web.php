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
        $configHost = parse_url(admin_setting('app_url'), PHP_URL_HOST);
        
        if ($requestHost !== $configHost) {
            abort(403);
        }
    }

    $theme = admin_setting('frontend_theme', 'Xboard');
    $themeService = new ThemeService();

    try {
        if (!$themeService->exists($theme)) {
            if ($theme !== 'Xboard') {
                Log::warning('Theme not found, switching to default theme', ['theme' => $theme]);
                $theme = 'Xboard';
                admin_setting(['frontend_theme' => $theme]);
            }
            $themeService->switch($theme);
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

        $renderParams = [
            'title' => admin_setting('app_name', 'Xboard'),
            'theme' => $theme,
            'version' => app(UpdateService::class)->getCurrentVersion(),
            'description' => admin_setting('app_description', 'Xboard is best'),
            'logo' => admin_setting('logo'),
            'theme_config' => $themeService->getConfig($theme)
        ];
        return view('theme::' . $theme . '.dashboard', $renderParams);
    } catch (Exception $e) {
        Log::error('Theme rendering failed', [
            'theme' => $theme,
            'error' => $e->getMessage()
        ]);
        abort(500, '主题加载失败');
    }
});

//TODO:: 兼容
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))), function () {
    return view('admin', [
        'title' => admin_setting('app_name', 'XBoard'),
        'theme_sidebar' => admin_setting('frontend_theme_sidebar', 'light'),
        'theme_header' => admin_setting('frontend_theme_header', 'dark'),
        'theme_color' => admin_setting('frontend_theme_color', 'default'),
        'background_url' => admin_setting('frontend_background_url'),
        'version' => app(UpdateService::class)->getCurrentVersion(),
        'logo' => admin_setting('logo'),
        'secure_path' => admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))))
    ]);
});

// SB-ENT-INV-01: enterprise inventory admin page (data via the V2 admin API)
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . '/suzu-enterprise', function () {
    return view('admin.enterprise-inventory', [
        'title' => admin_setting('app_name', 'XBoard'),
        'apiBase' => dirname(route('suzu.enterprise.purposes', absolute: false)),
    ]);
});

// SB-RELAY-01: relay management admin page (中转管理, data via the V2 admin API)
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . '/suzu-relay', function () {
    return view('admin.relay-management', [
        'title' => admin_setting('app_name', 'XBoard'),
        'apiBase' => dirname(route('suzu.relay.machines', absolute: false)),
        'roleUrl' => route('admin.machine.set-role', absolute: false),
    ]);
});

// Business plans batch 3: dedicated-VPS 待处理订单 admin page (data via the V2 admin API)
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . '/suzu-machine-orders', function () {
    return view('admin.machine-fulfillment', [
        'title' => admin_setting('app_name', 'XBoard'),
        'apiBase' => dirname(route('suzu.machine-fulfillment.queue', absolute: false)),
    ]);
});

// 线路健康 admin page (SB-AUTOHEAL shadow overview + SB-LOG LOG-0 probes;
// data via the V2 admin API: suzu/autoheal/overview + suzu/health/activity)
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . '/suzu-health', function () {
    return view('admin.line-health', [
        'title' => admin_setting('app_name', 'XBoard'),
        'apiBase' => dirname(route('suzu.health.activity', absolute: false)),
        'overviewBase' => dirname(route('suzu.autoheal.overview', absolute: false)),
    ]);
});

// LOG-3C: restricted destination investigation workbench (L1/L2/L3, freeze, adjudication, rules).
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . '/suzu-log3-investigation', function () {
    return view('admin.log3-investigation', [
        'title' => admin_setting('app_name', 'XBoard'),
        'apiBase' => dirname(route('log3.entry-mappings', absolute: false)),
    ]);
});

Route::get('/' . (admin_setting('subscribe_path', 's')) . '/{token}', [\App\Http\Controllers\V1\Client\ClientController::class, 'subscribe'])
    ->middleware('client')
    ->name('client.subscribe');