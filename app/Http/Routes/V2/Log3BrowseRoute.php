<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Diagnostics\Log3BrowseController;
use Illuminate\Contracts\Routing\Registrar;

class Log3BrowseRoute
{
    public function map(Registrar $router): void
    {
        // R-3 rename dual-accept: browse-log renamed to browse; the old
        // prefix stays live for un-upgraded fleet nodes. Both prefixes use
        // the same machine-auth middleware and controller.
        foreach (['diagnostics/browse-log', 'diagnostics/browse'] as $prefix) {
            $router->group([
                'prefix' => $prefix,
                'middleware' => \App\Http\Middleware\Log3DestlogMachineAuth::class,
            ], function (Registrar $router) {
                $router->post('batches', [Log3BrowseController::class, 'ingest']);
            });
        }
    }
}
