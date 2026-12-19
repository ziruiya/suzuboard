<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Diagnostics\AutohealIngestController;
use Illuminate\Routing\Router;

class AutohealRoute
{
    public function map(Router $router): void
    {
        // [AUTOHEAL SHADOW STOPPED 2026-12-10 by user order] $router->post('diagnostics/autoheal/ingest', AutohealIngestController::class);
    }
}
