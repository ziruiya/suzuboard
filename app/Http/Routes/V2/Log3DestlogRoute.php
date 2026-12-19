<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Diagnostics\Log3DestlogController;
use Illuminate\Contracts\Routing\Registrar;

class Log3DestlogRoute
{
    public function map(Registrar $router): void
    {
        $router->group([
            'prefix' => 'diagnostics/destlog',
            'middleware' => \App\Http\Middleware\Log3DestlogMachineAuth::class,
        ], function (Registrar $router) {
            $router->get('commands', [Log3DestlogController::class, 'commands']);
            $router->post('slices', [Log3DestlogController::class, 'ingest']);
            $router->post('commands/{id}/ack', [Log3DestlogController::class, 'ack'])->whereNumber('id');
        });
    }
}
