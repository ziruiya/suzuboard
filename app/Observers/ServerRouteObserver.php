<?php

namespace App\Observers;

use App\Models\Server;
use App\Models\ServerRoute;
use App\Services\NodeSyncService;

class ServerRouteObserver
{
    public function updated(ServerRoute $route): void
    {
        $this->notifyAffectedNodes($route->id);
    }

    public function deleted(ServerRoute $route): void
    {
        $this->notifyAffectedNodes($route->id);
    }

    private function notifyAffectedNodes(int $routeId): void
    {
        // F-P-14-28: push the route_ids membership test into the query
        // (JSON contains, both stored element forms) instead of loading
        // every visible server and filtering in PHP memory.
        $servers = Server::where('show', 1)
            ->where(function ($query) use ($routeId) {
                $query->whereJsonContains('route_ids', (string) $routeId)
                    ->orWhereJsonContains('route_ids', $routeId);
            })
            ->get(['id']);

        foreach ($servers as $server) {
            NodeSyncService::notifyConfigUpdated($server->id);
        }
    }
}
