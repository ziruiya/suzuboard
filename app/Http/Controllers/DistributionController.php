<?php

namespace App\Http\Controllers;

use App\Services\Pool\DistributionService;
use Illuminate\Http\Request;

/**
 * FIX-D1: public distribution (landing) surface, native to the panel.
 *
 * GET /go               landing page: shows nothing but one neutral
 *                       button; the page source contains no pool name
 *                       and no feature words.
 * GET /api/current-name issuance endpoint (candidate equivalent):
 *                       vid cookie pins the visitor (Max-Age 30 days,
 *                       SameSite=Lax), sha256(vid) mod N picks one name
 *                       from the issuance set; the landing-layer names
 *                       are never in that set. When the set is empty the
 *                       response is 503 {"error":"no_available_name"}
 *                       and contains no name at all.
 *
 * The endpoint+JS shape (rather than a server-rendered href) keeps the
 * landing page itself byte-identical for every visitor and name-free,
 * exactly like the candidate: the assigned name only ever travels in
 * the JSON response to the visitor who was assigned it.
 */
class DistributionController extends Controller
{
    public function landing()
    {
        return response()
            ->view('distribution.landing')
            ->header('Cache-Control', 'no-store');
    }

    public function currentName(Request $request, DistributionService $service)
    {
        $vid = $request->cookie('vid');
        $isNew = !is_string($vid) || $vid === '';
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
        if ($isNew) {
            // Candidate: vid=%s; Path=/; Max-Age=2592000; SameSite=Lax
            $response->withCookie(cookie('vid', $vid, 43200, '/', null, false, false, false, 'lax'));
        }
        return $response;
    }
}
