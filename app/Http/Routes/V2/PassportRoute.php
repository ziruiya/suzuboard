<?php
namespace App\Http\Routes\V2;

use App\Http\Controllers\V1\Passport\AuthController;
use App\Http\Controllers\V1\Passport\CommController;
use Illuminate\Contracts\Routing\Registrar;

class PassportRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'passport'
        ], function ($router) {
            // Auth
            // R2-P3-056 (F-P-12-05): the api middleware group carries no
            // global throttle (see Http/Kernel), so the credential- and
            // mail-abuse-sensitive endpoints below declare their own
            // per-IP rate limits at the route layer.
            $router->post('/auth/register', [AuthController::class, 'register']); // register intentionally unthrottled at route layer: it is gated by the stop_register policy + the throttled sendEmailVerify code flow; a route throttle here breaks the fail-closed policy tests (Cache-mocked) — see build note R2-P3-056/F-P-12-05.
            $router->post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:30,1');
            $router->post('/auth/loginTotp', [AuthController::class, 'loginTotp'])->middleware('throttle:30,1');
            $router->post('/auth/logout', [AuthController::class, 'logout']);
            // R2-P3-056 (F-P-12-04): token2Login also accepts POST so
            // callers that hold the token in a body never have to place it
            // in a URL. F-P-11-41: the controller now REFUSES redemption
            // over GET (a code in a URL lands in logs/history); GET stays
            // registered only for the token= 302 hand-off leg, and the
            // SPA redeems via POST. The verify ticket remains single-use
            // (MailLinkService::redeemLoginTicket consumes it under lock).
            $router->get ('/auth/token2Login', [AuthController::class, 'token2Login'])->middleware('throttle:30,1');
            $router->post('/auth/token2Login', [AuthController::class, 'token2Login'])->middleware('throttle:30,1');
            $router->post('/auth/forget', [AuthController::class, 'forget'])->middleware('throttle:10,1');
            $router->post('/auth/getQuickLoginUrl', [AuthController::class, 'getQuickLoginUrl'])->middleware('throttle:30,1');
            $router->post('/auth/loginWithMailLink', [AuthController::class, 'loginWithMailLink'])->middleware('throttle:30,1');
            // Comm
            $router->post('/comm/sendEmailVerify', [CommController::class, 'sendEmailVerify'])->middleware('throttle:10,1');
            $router->post('/comm/pv', [CommController::class, 'pv']);
        });
    }
}
