<?php

namespace App\Http\Controllers\V2\Diagnostics;

use App\Http\Controllers\Controller;
use App\Services\Log3\BrowseLogIngest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class Log3BrowseController extends Controller
{
    /**
     * POST /api/v2/diagnostics/browse-log/batches
     *
     * Machine-authenticated (Log3DestlogMachineAuth, same identity as
     * destlog). Accepts either one part of a (node, hour) lite row set
     * or a repair-report-only payload (repair_unavailable, no hour
     * fields). Protocol semantics live in BrowseLogIngest.
     */
    public function ingest(Request $request, BrowseLogIngest $ingest): JsonResponse
    {
        $machine = $request->attributes->get('machine_info');
        if (!$machine) {
            // F-P-09-36: auth middleware missing/drifted - refuse
            // explicitly instead of dereferencing null into a 500.
            return response()->json(['status' => 'rejected', 'reason' => 'machine_auth_missing'], 401);
        }
        $payload = $request->all();
        // F-P-09-37: rows cap applies to every payload shape,
        // including repair-report-only payloads without hour fields.
        if (isset($payload['rows']) && (!is_array($payload['rows']) || count($payload['rows']) > 1000)) {
            return response()->json(['status' => 'rejected', 'reason' => 'rows_limit_exceeded'], 422);
        }

        if (!isset($payload['machine_id']) || (int) $payload['machine_id'] !== (int) $machine->id
            || !isset($payload['node_id']) || !is_int($payload['node_id'])) {
            return response()->json(['status' => 'rejected', 'reason' => 'machine_mismatch'], 403);
        }
        if (array_key_exists('hour_start_utc', $payload)) {
            foreach (['part_no', 'total_parts', 'total_rows', 'full_sha256', 'part_sha256', 'rows'] as $field) {
                if (!array_key_exists($field, $payload)) {
                    return response()->json(['status' => 'rejected', 'reason' => 'missing_' . $field], 422);
                }
            }
            if (!is_int($payload['hour_start_utc']) || !is_int($payload['part_no'])
                || !is_int($payload['total_parts']) || !is_int($payload['total_rows'])
                || !is_string($payload['full_sha256']) || !preg_match('/\A[0-9a-fA-F]{64}\z/', $payload['full_sha256'])
                || !is_string($payload['part_sha256']) || !preg_match('/\A[0-9a-fA-F]{64}\z/', $payload['part_sha256'])
                || !is_array($payload['rows'])) {
                return response()->json(['status' => 'rejected', 'reason' => 'invalid_payload'], 422);
            }
        }

        $result = $ingest->handle($machine, $payload);

        return response()->json($result['body'], $result['status']);
    }
}
