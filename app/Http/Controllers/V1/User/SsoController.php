<?php

namespace App\Http\Controllers\V1\User;

use App\Helpers\ResponseEnum;
use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * GLOBAL-ENTRY-20261221: same-origin relay for the global-site entry
 * in the user panel sidebar (design §4, approach A).
 *
 * The SPA cannot call browser-api directly - browser-api sends no
 * CORS headers and the panel is served from rotating issuance names,
 * so every panel origin is cross-origin to www.suzu.life. This
 * endpoint performs the ticket call server-side instead:
 *
 *   POST /api/v1/user/sso/globalTicket   (user middleware)
 *     -> POST {SSO_BROWSER_API_BASE}/auth/ticket
 *          Authorization: <the caller's own header, forwarded as-is>
 *          {"target_origin": <server-side constant>}
 *     <- {data: {redirect_url: "<global origin>/?ticket=<ticket>"}}
 *
 * Security invariants (do not weaken):
 *  - target_origin is a server-side config constant. Nothing in the
 *    request body is read, so the client can never steer the ticket
 *    to another origin (no open redirect, no allowlist bypass).
 *  - The browser's Origin header is NOT forwarded; the loopback call
 *    carries none, which is exactly what browser-api's origin
 *    consistency check expects.
 *  - The ticket value and the Authorization header never touch a
 *    log: this route group has no request-logging middleware and
 *    this controller logs nothing.
 *  - Entitlement is not judged here. The relay only ferries the
 *    caller's credential; browser-api verifies it against
 *    /user/info and computes plan_valid itself.
 *
 * Error mapping (design §4.3):
 *  - browser-api 401 (invalid_auth) -> 401 "login expired" wording;
 *  - browser-api 503 (store_unavailable) and any transport failure
 *    or timeout -> 503 "global site temporarily unavailable";
 *  - any other browser-api error -> its own message is passed
 *    through in the standard fail envelope at its own HTTP status.
 *    A redirect_url is only ever produced from a verified ticket
 *    response - failures never fabricate a jump.
 */
class SsoController extends Controller
{
    public function globalTicket(Request $request)
    {
        $base = (string) config('sso.browser_api_base');
        $origin = (string) config('sso.global_origin');
        $timeout = (int) config('sso.ticket_timeout_seconds', 5);

        try {
            $response = Http::timeout($timeout > 0 ? $timeout : 5)
                ->withHeaders([
                    'Authorization' => (string) $request->header('Authorization', ''),
                    'Accept' => 'application/json',
                ])
                ->post($base . '/auth/ticket', [
                    'target_origin' => $origin,
                ]);
        } catch (ConnectionException $e) {
            return $this->fail([503002, '全球站暂时不可用，请稍后再试']);
        }

        $status = $response->status();
        $ticket = $response->json('ticket');
        if ($status === 200 && $response->json('ok') === true && is_string($ticket) && $ticket !== '') {
            return $this->success([
                'redirect_url' => $origin . '/?ticket=' . urlencode($ticket),
            ]);
        }

        if ($status === 401) {
            return $this->fail(ResponseEnum::CLIENT_HTTP_UNAUTHORIZED_EXPIRED);
        }
        if ($status === 503) {
            return $this->fail([503002, '全球站暂时不可用，请稍后再试']);
        }

        $message = $response->json('message');
        if (!is_string($message) || $message === '') {
            $message = '全球站暂时不可用，请稍后再试';
        }
        $code = ($status >= 400 && $status <= 599) ? $status : 500;
        return $this->fail([$code * 1000 + 2, $message]);
    }
}
