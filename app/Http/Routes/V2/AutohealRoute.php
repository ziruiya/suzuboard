<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Diagnostics\AutohealIngestController;
use Illuminate\Routing\Router;

class AutohealRoute
{
    public function map(Router $router): void
    {
        $router->post('diagnostics/autoheal/ingest', AutohealIngestController::class);
    }
}
