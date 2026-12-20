<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Diagnostics\Log3DestlogController;
use Illuminate\Contracts\Routing\Registrar;

class Log3DestlogRoute
{
    public function map(Registrar $router): void
    {
        // R-3 rename dual-accept: destlog renamed to dest; the old prefix
        // stays live for un-upgraded fleet nodes. Both prefixes use the
        // same machine-auth middleware and controller.
        foreach (['diagnostics/destlog', 'diagnostics/dest'] as $prefix) {
            $router->group([
                'prefix' => $prefix,
                'middleware' => \App\Http\Middleware\Log3DestlogMachineAuth::class,
            ], function (Registrar $router) {
                $router->get('commands', [Log3DestlogController::class, 'commands']);
                $router->post('slices', [Log3DestlogController::class, 'ingest']);
                $router->post('commands/{id}/ack', [Log3DestlogController::class, 'ack'])->whereNumber('id');
            });
        }
    }
}
