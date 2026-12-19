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
            $router->match(['GET', 'POST'], '/resetSecurity', [UserController::class, 'resetSecurity']);
            $router->post('/revokePrevToken', [UserController::class, 'revokePrevToken']);
            $router->get('/info', [UserController::class, 'info']);
            $router->get('/trafficTopup', [TrafficTopupController::class, 'status']);
            $router->post('/trafficTopup/claim', [TrafficTopupController::class, 'claim']);
            $router->post('/trafficTopup/purchase', [TrafficTopupController::class, 'purchase']);
        });
    }
}
