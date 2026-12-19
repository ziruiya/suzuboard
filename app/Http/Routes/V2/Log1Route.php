<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Diagnostics\Log1IngestController;
use Illuminate\Routing\Router;

class Log1Route
{
    public function map(Router $router): void
    {
        $router->post('diagnostics/log1/ingest', Log1IngestController::class);
    }
}
