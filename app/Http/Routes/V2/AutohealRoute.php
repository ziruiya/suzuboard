<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Diagnostics\AutohealIngestController;
use Illuminate\Routing\Router;

class AutohealRoute
{
    public function map(Router $router): void
    {
        // [AUTOHEAL SHADOW STOPPED 2026-12-10 by user order] $router->post('diagnostics/autoheal/ingest', AutohealIngestController::class);
        // R-3 rename (path registration only, NOT enabled): the renamed
        // successor of the path above is diagnostics/health/ingest.
        // DEVIATION from e1b0abb (merge adjudication, 2026-12-21): e1b0abb
        // registered this successor as a live route on the same handler,
        // which would have revived the autoheal ingest stopped on
        // 2026-12-10 under its new name. Per the adjudication the stop is
        // maintained, so the successor is recorded here in the same
        // disabled (commented-out) form as the old path and accepts
        // nothing; re-enable only by a new user order.
        // [AUTOHEAL SHADOW STOPPED 2026-12-10 by user order] $router->post('diagnostics/health/ingest', AutohealIngestController::class);
    }
}
