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
        $maxBody = (int) config('autoheal.ingest_max_body_bytes', 262144);
        if ($maxBody <= 0) {
            // F-P-09-32: a missing/invalid config must fail as an
            // explicit default, never as a silent reject-everything 0.
            $maxBody = 262144;
        }
        if (strlen($body) > $maxBody) {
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
        // F-P-09-31 (mitigation): per-machine ingest rate cap. Full
        // replay proofing needs a protocol field (timestamp/nonce)
        // the current machine protocol does not carry; the cap bounds
        // replay volume with a leaked token. Residual logged in build.
        $rateKey = 'autoheal_ingest:' . $machine->id;
        $hits = (int) \Illuminate\Support\Facades\Cache::get($rateKey, 0);
        if ($hits >= 120) {
            return response()->json(['ack' => false, 'code' => 'RATE_LIMITED'], 429);
        }
        \Illuminate\Support\Facades\Cache::put($rateKey, $hits + 1, now()->addMinute());
        $ingest = new HealthIngest(JudgementEngine::fromConfig());
        $count = $ingest->receive($payload, CarbonImmutable::now('UTC'), (int) $machine->id);
        return response()->json(['ack' => true, 'code' => 'RECORDED', 'observations' => $count], 202);
    }
}
