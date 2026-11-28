<?php

namespace App\Http\Controllers\V2\Diagnostics;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Log1\Inbox;
use App\Services\Log1\Report;
use App\Services\ServerService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JsonException;
use stdClass;
use Throwable;

class Log1IngestController extends Controller
{
    public function __invoke(Request $request, Inbox $inbox): JsonResponse
    {
        $received = CarbonImmutable::now('UTC');
        if (!$request->isJson() || $request->query()) {
            return $this->ack(415, 'JSON_BODY_REQUIRED');
        }
        $body = $request->getContent();
        if (strlen($body) > config('log1.max_body_bytes')) {
            return $this->ack(413, 'REPORT_TOO_LARGE');
        }

        try {
            $decoded = json_decode($body, false, 8, JSON_THROW_ON_ERROR);
            if (!$decoded instanceof stdClass) {
                return $this->ack(422, 'INVALID_REPORT');
            }
            $report = Report::parse($decoded, $received);
        } catch (JsonException) {
            return $this->ack(422, 'INVALID_REPORT');
        } catch (ValidationException $exception) {
            return response()->json(['ack' => false, 'code' => 'INVALID_REPORT', 'errors' => $exception->errors()], 422);
        }

        try {
            $machine = ServerMachine::query()->find($report['machine_id']);
            if (!$machine || !$machine->token || !hash_equals($machine->token, $report['token'])) {
                return $this->ack(401, 'INVALID_MACHINE');
            }
            if (!$machine->is_active) {
                return $this->ack(403, 'MACHINE_DISABLED');
            }
            $node = Server::query()->where('machine_id', $machine->id)->find($report['node_id']);
            if (!$node || !ServerService::isMachineDeliverable($node)) {
                return $this->ack(403, 'NODE_NOT_DELIVERABLE');
            }

            unset($report['machine_id'], $report['token'], $report['type']);

            return match ($inbox->receive($report, $received)) {
                'accepted' => $this->ack(202, 'QUEUED'),
                'repeat' => $this->ack(200, 'ALREADY_RECEIVED'),
                'conflict' => $this->ack(409, 'REPORT_CONFLICT'),
                'full' => $this->ack(503, 'INBOX_FULL'),
            };
        } catch (Throwable) {
            // Query errors may include bound data. Return a fixed diagnostic status.
            return $this->ack(503, 'DIAGNOSTIC_STORAGE_UNAVAILABLE');
        }
    }

    private function ack(int $status, string $code): JsonResponse
    {
        return response()->json(['ack' => $status < 300, 'code' => $code], $status);
    }
}
