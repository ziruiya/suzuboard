<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\Pool\DistributionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * FIX3 (was FIX-D1): admin status surface for the native distribution page.
 *
 * Shell-page structure (same as suzu-health and the other suzu admin
 * pages): the web route at /{secure_path}/suzu-distribution renders
 * only the blade shell via index() and carries NO pool name data, so
 * it needs no token guard of its own. The actual data is served by
 * status() through the V2 AdminRoute group (['admin', 'log'] ->
 * App\Http\Middleware\Admin: sanctum user, is_admin, not banned,
 * otherwise 403), and the shell's JS calls it with the admin token
 * header (admin.partials.api-token readAdminToken()).
 *
 * Why not guard the page itself: the 'admin' middleware only accepts
 * a Sanctum Bearer token in the Authorization header, which a browser
 * full-page navigation cannot supply from localStorage, so a real
 * admin session clicking the menu always got 403. Guarding the data
 * endpoint instead keeps the name lists protected without breaking
 * the page.
 *
 * Shows the two layers separately (user ruling 2026-12-20 17:09):
 * landing-layer names vs issuance-layer names, with any name present
 * in both layers flagged as a conflict (issuance refuses it).
 * Read-only: no control mutates registry data.
 */
class DistributionStatusController extends Controller
{
    public function index(Request $request)
    {
        return view('admin.distribution-status', [
            'title' => admin_setting('app_name', 'Suzu'),
            'apiBase' => dirname(route('suzu.distribution.status', absolute: false)),
        ]);
    }

    public function status(Request $request, DistributionService $service): JsonResponse
    {
        return response()->json([
            'landingNames' => $service->landingNames(),
            'issuableNames' => $service->issuableNames(),
            'conflicts' => $service->conflicts(),
            'excluded' => $service->excludedLabels(),
            'activeTotal' => $service->activeCount(),
            'landingConfigured' => $service->landingConfigured(),
            'invalidLandingEntries' => $service->invalidLandingEntries(),
        ]);
    }
}
