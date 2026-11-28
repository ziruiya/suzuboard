<?php

namespace App\Http\Controllers\V2\Diagnostics;

use App\Http\Controllers\Controller;
use App\Models\ServerMachine;
use App\Services\Autoheal\HealthIngest;
use App\Services\Autoheal\JudgementEngine;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * AUTOHEAL H0 ingest: machine-token authenticated, JSON only.
 * This is the ONLY autoheal write endpoint and it can only record
 * observations - there is no action/execute endpoint in H0 (G4).
 */
class AutohealIngestController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (!$request->isJson() || $request->query()) {
            return response()->json(['ack' => false, 'code' => 'JSON_BODY_REQUIRED'], 415);
        }
        $body = $request->getContent();
        if (strlen($body) > (int) config('autoheal.ingest_max_body_bytes')) {
            return response()->json(['ack' => false, 'code' => 'REPORT_TOO_LARGE'], 413);
        }
        $payload = json_decode($body, true);
        if (!is_array($payload) || empty($payload['machine_id']) || empty($payload['token'])) {
            return response()->json(['ack' => false, 'code' => 'INVALID_REPORT'], 422);
        }
        $machine = ServerMachine::query()->find((int) $payload['machine_id']);
        if (!$machine || !$machine->token || !hash_equals($machine->token, (string) $payload['token'])) {
            return response()->json(['ack' => false, 'code' => 'INVALID_MACHINE'], 401);
        }
        if (!$machine->is_active) {
            return response()->json(['ack' => false, 'code' => 'MACHINE_DISABLED'], 403);
        }
        $ingest = new HealthIngest(JudgementEngine::fromConfig());
        $count = $ingest->receive($payload, CarbonImmutable::now('UTC'));
        return response()->json(['ack' => true, 'code' => 'RECORDED', 'observations' => $count], 202);
    }
}
