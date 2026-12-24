<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\NodeResource;
use App\Models\User;
use App\Services\ServerService;
use App\Services\UserService;
use Illuminate\Http\Request;

class ServerController extends Controller
{
    public function fetch(Request $request)
    {
        $user = User::find($request->user()->id);
        $servers = [];
        $userService = new UserService();
        if ($userService->isAvailable($user)) {
            $servers = ServerService::getAvailableServers($user);
        }
        $eTag = sha1(json_encode(array_column($servers, 'cache_key')));
        // F-P-05-02: If-None-Match is a comma-separated list of entity
        // tags (RFC 9110 §13.1.2); compare whole tags (weak comparison)
        // instead of a substring search, which let any header merely
        // containing the sha1 hit the 304 path.
        $ifNoneMatch = (string) $request->header('If-None-Match', '');
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*') {
                return response(null, 304);
            }
            if (str_starts_with($candidate, 'W/')) {
                $candidate = trim(substr($candidate, 2));
            }
            $candidate = trim($candidate, '"');
            if ($candidate !== '' && hash_equals($eTag, $candidate)) {
                return response(null, 304);
            }
        }
        $data = NodeResource::collection($servers);
        return response([
            'data' => $data
        ])->header('ETag', "\"{$eTag}\"");
    }
}
