<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * SB-AUTOHEAL H0 health overview - READ ONLY.
 * Object tree + four-dimension states + root events + simulated
 * transactions + alerts + sampling accounting. No mutating routes exist.
 */
class AutohealController extends Controller
{
    public function overview(): JsonResponse
    {
        $objects = DB::table('autoheal_objects as o')
            ->leftJoin('autoheal_health_states as h', 'h.object_id', '=', 'o.id')
            ->select('o.id', 'o.object_type', 'o.object_key', 'o.display_name', 'o.parent_object_id',
                'o.lifecycle_state', 'o.fixed_exit_dependency',
                'h.health_state', 'h.fault_domain', 'h.remediation_state', 'h.root_event_id', 'h.last_evidence_at')
            // F-P-05-14: bounded like the other collections below.
            ->orderBy('o.object_type')->orderBy('o.id')->limit(1000)->get();

        $edges = DB::table('autoheal_object_edges')->limit(1000)->get(['from_object_id', 'to_object_id', 'edge_type']);

        $rootEvents = DB::table('autoheal_root_events as re')
            ->select('re.*')
            ->orderByDesc('re.id')->limit(50)->get();
        // F-P-05-14: the per-event objects/impact lookups were an N+1
        // (up to 100 extra queries for 50 events); batch both lookups
        // once and group in memory. Impact keeps "latest row per event"
        // semantics (rows arrive id-desc, first per event wins).
        $eventIds = $rootEvents->pluck('id')->all();
        $objectsByEvent = $eventIds === [] ? collect() : DB::table('autoheal_root_event_objects')
            ->whereIn('root_event_id', $eventIds)
            ->get(['root_event_id', 'object_id', 'is_root_cause'])
            ->groupBy('root_event_id');
        $impactByEvent = [];
        if ($eventIds !== []) {
            foreach (DB::table('autoheal_impact_estimates')->whereIn('root_event_id', $eventIds)->orderByDesc('id')->get() as $impact) {
                $impactByEvent[$impact->root_event_id] ??= $impact;
            }
        }
        $rootEvents = $rootEvents->map(function ($e) use ($objectsByEvent, $impactByEvent) {
            $e->objects = ($objectsByEvent->get($e->id) ?? collect())
                ->map(fn ($o) => (object) ['object_id' => $o->object_id, 'is_root_cause' => $o->is_root_cause])
                ->values();
            $e->impact = $impactByEvent[$e->id] ?? null;
            return $e;
        });

        return response()->json([
            'shadow_only' => true,
            'objects' => $objects,
            'edges' => $edges,
            'root_events' => $rootEvents,
            'sim_transactions' => DB::table('autoheal_sim_transactions')->orderByDesc('id')->limit(100)->get(),
            'alerts' => DB::table('autoheal_alerts')->orderByDesc('id')->limit(100)->get(),
            'system_checks' => DB::table('autoheal_system_checks')->orderByDesc('id')->limit(20)->get(),
            'credential_checks' => DB::table('autoheal_credential_checks')->limit(100)->get(),
        ]);
    }
}
