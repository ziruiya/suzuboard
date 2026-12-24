<?php

namespace App\Http\Middleware;

use Illuminate\Auth\Middleware\Authenticate as Middleware;
use Illuminate\Http\Request;

class Authenticate extends Middleware
{
    /**
     * Get the path the user should be redirected to when they are not authenticated.
     */
    protected function redirectTo(Request $request): ?string
    {
        // F-P-10-12: API-only panel — unauthenticated requests never
        // redirect to a login page (the stock ternary returned null on
        // both branches).
        return null;
    }
}
