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
        //
        // @deprecated R2-P3-056 (F-P-12-02): the legacy prefix
        // 'diagnostics/browse-log' is deprecated. It is registered only
        // while config('log3.legacy_prefixes_enabled') is true; operators
        // retire it fleet-wide by setting LOG3_LEGACY_PREFIXES=false once
        // every node has upgraded to 'diagnostics/browse'.
        $prefixes = ['diagnostics/browse'];
        if (config('log3.legacy_prefixes_enabled', true)) {
            array_unshift($prefixes, 'diagnostics/browse-log');
        }
        foreach ($prefixes as $prefix) {
            $router->group([
                'prefix' => $prefix,
                'middleware' => \App\Http\Middleware\Log3DestlogMachineAuth::class,
            ], function (Registrar $router) {
                $router->post('batches', [Log3BrowseController::class, 'ingest']);
            });
        }
    }
}
