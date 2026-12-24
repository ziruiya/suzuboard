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
        //
        // @deprecated R2-P3-056 (F-P-12-03): the legacy prefix
        // 'diagnostics/destlog' (including the commands pull and the ack
        // write endpoint) is deprecated. It is registered only while
        // config('log3.legacy_prefixes_enabled') is true; operators retire
        // it fleet-wide by setting LOG3_LEGACY_PREFIXES=false once every
        // node has upgraded to 'diagnostics/dest'.
        $prefixes = ['diagnostics/dest'];
        if (config('log3.legacy_prefixes_enabled', true)) {
            array_unshift($prefixes, 'diagnostics/destlog');
        }
        foreach ($prefixes as $prefix) {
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
