<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Diagnostics\Log3BrowseController;
use Illuminate\Contracts\Routing\Registrar;

class Log3BrowseRoute
{
    public function map(Registrar $router): void
    {
        $router->group([
            'prefix' => 'diagnostics/browse-log',
            'middleware' => \App\Http\Middleware\Log3DestlogMachineAuth::class,
        ], function (Registrar $router) {
            $router->post('batches', [Log3BrowseController::class, 'ingest']);
        });
    }
}
