<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Diagnostics\Log1IngestController;
use Illuminate\Routing\Router;

class Log1Route
{
    public function map(Router $router): void
    {
        // F-P-12-01: both ingest paths carry explicit machine-auth
        // middleware at the route layer (as the Log3 routes already
        // did); authentication no longer rests solely on the controller.
        $router->group(['middleware' => \App\Http\Middleware\Log1MachineAuth::class], function (Router $router) {
            $router->post('diagnostics/log1/ingest', Log1IngestController::class);
            // R-3 rename dual-accept: log1 renamed to logs; the old path stays
            // live for un-upgraded fleet nodes, both hit the same handler.
            $router->post('diagnostics/logs/ingest', Log1IngestController::class);
        });
    }
}
