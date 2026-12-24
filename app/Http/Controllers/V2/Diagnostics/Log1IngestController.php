<?php

namespace App\Http\Controllers\V2\Diagnostics;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Log1\Inbox;
use App\Services\Log1\Report;
use App\Services\Log2\ForensicInbox;
use App\Services\Log2\ForensicReport;
use App\Services\Log2\Schema as Log2Schema;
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
    public function __invoke(Request $request, Inbox $inbox, ForensicInbox $forensicInbox): JsonResponse
    {
        $received = CarbonImmutable::now('UTC');
        if (!$request->isJson() || $request->query()) {
            return $this->ack(415, 'JSON_BODY_REQUIRED');
        }
        $body = $request->getContent();
        if (strlen($body) > config('log1.max_body_bytes')) {
            return $this->ack(413, 'REPORT_TOO_LARGE');
        }

        $type = null;
        $machine = null;
        try {
            $decoded = json_decode($body, false, 8, JSON_THROW_ON_ERROR);
            if (!$decoded instanceof stdClass) {
                return $this->ack(422, 'INVALID_REPORT');
            }
            $type = $decoded->type ?? null;
            if ($type === 'diag.m1.v1') {
                // F-P-09-35: authenticate BEFORE parsing, matching the
                // forensic branch order - unauthenticated input must
                // not reach the m1 parser's full logic.
                try {
                    $machine = $this->authenticatedMachine($decoded);
                } catch (Throwable) {
                    return $this->ack(503, 'DIAGNOSTIC_STORAGE_UNAVAILABLE');
                }
                if (!$machine) {
                    return $this->ack(401, 'INVALID_MACHINE');
                }
                $report = Report::parse($decoded, $received);
            } elseif ($type === Log2Schema::TYPE) {
                try {
                    $machine = $this->authenticatedMachine($decoded);
                } catch (Throwable) {
                    return $this->ack(503, 'DIAGNOSTIC_STORAGE_UNAVAILABLE');
                }
                if (!$machine) {
                    return $this->ack(401, 'INVALID_MACHINE');
                }
                try {
                    $report = ForensicReport::parse($decoded, $received);
                } catch (ValidationException $exception) {
                    try {
                        $forensicInbox->refuse();
                    } catch (Throwable) {
                        return $this->ack(503, 'DIAGNOSTIC_STORAGE_UNAVAILABLE');
                    }

                    return response()->json([
                        'ack' => false, 'code' => 'INVALID_REPORT', 'errors' => $exception->errors(),
                    ], 422);
                }
            } else {
                try {
                    if ($this->authenticatedMachine($decoded)) {
                        $forensicInbox->refuse();
                    }
                } catch (Throwable) {
                    return $this->ack(503, 'DIAGNOSTIC_STORAGE_UNAVAILABLE');
                }

                return $this->ack(422, 'INVALID_REPORT');
            }
        } catch (JsonException) {
            return $this->ack(422, 'INVALID_REPORT');
        } catch (ValidationException $exception) {
            return response()->json(['ack' => false, 'code' => 'INVALID_REPORT', 'errors' => $exception->errors()], 422);
        }

        try {
            // diag.m1.v1 was already authenticated before parse above
            // (F-P-09-35); $machine is set for both branches here.
            if (!$machine) {
                return $this->ack(401, 'INVALID_MACHINE');
            }
            if (!$machine->is_active) {
                return $this->ack(403, 'MACHINE_DISABLED');
            }
            $node = Server::query()->where('machine_id', $machine->id)->find($report['node_id']);
            if (!$node || !ServerService::isMachineDeliverable($node)) {
                return $this->ack(403, 'NODE_NOT_DELIVERABLE');
            }

            $machineId = (int) $report['machine_id'];
            unset($report['machine_id'], $report['token'], $report['type']);

            $result = $type === 'diag.m1.v1'
                ? $inbox->receive($report, $received)
                : $forensicInbox->receive($report, $received, $machineId);

            return match ($result) {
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

    private function authenticatedMachine(stdClass $body): ?ServerMachine
    {
        if (!isset($body->machine_id, $body->token) || !is_int($body->machine_id)
            || !is_string($body->token) || $body->token === '') {
            return null;
        }
        $machine = ServerMachine::query()->find($body->machine_id);

        return $machine && $machine->token && hash_equals($machine->token, $body->token) ? $machine : null;
    }

    private function ack(int $status, string $code): JsonResponse
    {
        return response()->json(['ack' => $status < 300, 'code' => $code], $status);
    }
}
