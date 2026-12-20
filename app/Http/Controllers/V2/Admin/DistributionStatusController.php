<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\Pool\DistributionService;
use Illuminate\Http\Request;

/**
 * FIX-D1: admin status surface for the native distribution page.
 * Server-rendered, read-only (no control mutates registry data).
 * Reachable from the admin navigation (运维管理 group) at
 * /{secure_path}/suzu-distribution. The route is gated by the
 * 'admin' middleware (same as the V2 admin API group):
 * unauthenticated and non-admin requests get 403 before any
 * name list is rendered.
 *
 * Shows the two layers separately (user ruling 2026-12-20 17:09):
 * landing-layer names vs issuance-layer names, with any name present
 * in both layers flagged as a conflict (issuance refuses it).
 */
class DistributionStatusController extends Controller
{
    public function index(Request $request, DistributionService $service)
    {
        return view('admin.distribution-status', [
            'title' => admin_setting('app_name', 'Suzu'),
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
