<?php
namespace App\Http\Routes\V2;

use App\Http\Controllers\V1\User\TrafficTopupController;
use App\Http\Controllers\V1\User\UserController;
use Illuminate\Contracts\Routing\Registrar;

class UserRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'user',
            'middleware' => 'user'
        ], function ($router) {
            // User
            // R2-P3-056 (F-P-12-07): resetSecurity is a state-changing
            // operation (rotates the subscription token) and no longer
            // accepts GET, which prefetchers/crawlers/cross-site embeds
            // could trigger. The current frontend POSTs with the account
            // password (which the controller re-verifies); a bare GET
            // could never succeed anyway because the password check
            // requires a body parameter.
            $router->post('/resetSecurity', [UserController::class, 'resetSecurity']);
            $router->post('/revokePrevToken', [UserController::class, 'revokePrevToken']);
            $router->get('/info', [UserController::class, 'info']);
            $router->get('/trafficTopup', [TrafficTopupController::class, 'status']);
            $router->post('/trafficTopup/claim', [TrafficTopupController::class, 'claim']);
            $router->post('/trafficTopup/purchase', [TrafficTopupController::class, 'purchase']);
        });
    }
}
