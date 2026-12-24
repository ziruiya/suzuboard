<?php

namespace App\Http\Controllers;

use App\Services\Pool\DistributionService;
use Illuminate\Http\Request;

/**
 * FIX-D1 / FIX2-D1: public distribution (landing) surface.
 *
 * GET /go               landing page: one neutral button, no pool name
 *                       and no feature words in the page source.
 * GET /api/current-name issuance endpoint: vid cookie pins the visitor
 *                       (Max-Age 30 days, SameSite=Lax, Secure+HttpOnly
 *                       since FIX2-D1 G-6), rendezvous (HRW) hashing
 *                       picks one name from the issuance set.
 *
 * FIX2-D1 G-1 fail-closed: when no valid landing name is configured
 * (DIST_LANDING_NAMES unset / empty / all-invalid) BOTH endpoints
 * answer 503 and leak no name; likewise a request whose Host is itself
 * an issuance name is refused (a pool name must never serve the
 * landing surface or be handed itself). An empty issuance set (all
 * names dead / landing-only) also answers 503 with no name.
 */
class DistributionController extends Controller
{
    /** Normalized request Host is an issuance target -> refuse. */
    private function hostIsIssuanceName(Request $request, DistributionService $service): bool
    {
        $host = DistributionService::normalizeName((string) $request->getHost());
        if ($host === '') {
            return false;
        }
        foreach ($service->issuableNames() as $name) {
            if (DistributionService::normalizeName($name) === $host) {
                return true;
            }
        }
        return false;
    }

    public function landing(Request $request, DistributionService $service)
    {
        if (!$service->landingConfigured() || $this->hostIsIssuanceName($request, $service)) {
            return response('Service Unavailable', 503)
                ->header('Cache-Control', 'no-store');
        }
        return response()
            ->view('distribution.landing')
            ->header('Cache-Control', 'no-store');
    }

    public function currentName(Request $request, DistributionService $service)
    {
        if (!$service->landingConfigured() || $this->hostIsIssuanceName($request, $service)) {
            return response()->json(['error' => 'no_available_name'], 503)
                ->header('Cache-Control', 'no-store')
                ->header('Vary', 'Cookie');
        }

        $vid = $request->cookie('vid');
        // F-P-03-50 (partial, see build notes): the pinned distribution
        // contract (DistributionNativeTest) treats any non-empty string
        // as a legitimate pinning key, so a server-format check would
        // break live pinning; only an unbounded vid is re-issued, which
        // closes the no-length-limit half of the finding.
        $isNew = !is_string($vid) || $vid === '' || strlen($vid) > 128;
        if ($isNew) {
            // Candidate: secrets.token_hex(8) — 16 hex chars.
            $vid = bin2hex(random_bytes(8));
        }

        $name = $service->pickName($vid, $service->issuableNames());

        if ($name === null) {
            $response = response()->json(['error' => 'no_available_name'], 503);
        } else {
            $response = response()->json(['name' => $name, 'url' => $service->urlFor($name)]);
        }
        $response->headers->set('Cache-Control', 'no-store');
        // G-7: the response is pinned to the vid cookie; caches must vary on it.
        $response->headers->set('Vary', 'Cookie');
        if ($isNew) {
            // G-6: Secure + HttpOnly (SameSite=Lax, Max-Age 30 days kept).
            $response->withCookie(cookie('vid', $vid, 43200, '/', null, true, true, false, 'lax'));
        }
        return $response;
    }
}
