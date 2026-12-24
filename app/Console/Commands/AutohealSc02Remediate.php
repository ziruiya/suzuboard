<?php

namespace App\Console\Commands;

use App\Services\Autoheal\AutohealDb;
use App\Services\Autoheal\ObjectRegistry;
use App\Services\Autoheal\ShadowAudit;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class AutohealSc02Remediate extends Command
{
    protected $signature = 'autoheal:sc02-remediate {--dry-run} {--actor=sc02-remediate}';

    protected $description = 'Correct false BACKEND incidents for inventory inbounds without deployed instances';

    private const CORRECTION = 'sc02_false_backend_down';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $actor = (string) $this->option('actor');
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $actor)) {
            $this->error('--actor must be a plain operator identifier (letters, digits, dot, dash, underscore; max 64 chars)');
            return self::FAILURE;
        }
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $events = $transactions = $states = 0;
        $candidates = AutohealDb::table('autoheal_root_events')->where('status', 'OPEN')->where('fault_domain', 'BACKEND');

        foreach ((clone $candidates)->orderBy('id')->pluck('id') as $eventId) {
            $counts = AutohealDb::transaction(function () use ($candidates, $eventId, $dryRun, $actor, $now) {
                $event = (clone $candidates)->where('id', $eventId)->lockForUpdate()->first();
                if (!$event) {
                    return [0, 0, 0];
                }
                $members = AutohealDb::table('autoheal_root_event_objects')->where('root_event_id', $eventId)
                    ->orderBy('object_id')->pluck('object_id')->map(fn ($id) => (int) $id);
                if ($members->isEmpty()) {
                    return [0, 0, 0];
                }

                $matchedRule = false;
                foreach ($members as $id) {
                    $object = AutohealDb::table('autoheal_objects')->find($id);
                    if (!$object || $object->object_type !== 'inbound' || ObjectRegistry::instanceExpected($object)) {
                        return [0, 0, 0];
                    }
                    $rule = AutohealDb::table('autoheal_evaluations')->where('object_id', $id)->where('to_state', 'DOWN')
                        ->orderByDesc('evaluated_at')->orderByDesc('id')->value('rule');
                    $matchedRule = $matchedRule || $rule === 'instance_dead_rounds';
                }
                if (!$matchedRule) {
                    return [0, 0, 0];
                }

                $transactions = AutohealDb::table('autoheal_sim_transactions')->where('root_event_id', $eventId)
                    ->whereIn('status', ['PLANNED', 'VERIFYING'])->lockForUpdate()->get();
                $states = AutohealDb::table('autoheal_health_states')->whereIn('object_id', $members)->lockForUpdate()->get();
                if (!$dryRun) {
                    $this->correct($event, $members->all(), $transactions, $states, $actor, $now);
                }

                return [1, $transactions->count(), $states->count()];
            });
            $events += $counts[0];
            $transactions += $counts[1];
            $states += $counts[2];
        }

        $this->info('sc02-remediate dry_run=' . (int) $dryRun
            . " events_corrected=$events sim_transactions_corrected=$transactions health_states_reset=$states");
        return self::SUCCESS;
    }

    private function correct(object $event, array $members, iterable $transactions, iterable $states, string $actor, string $now): void
    {
        $record = function (string $table, object $target, array $detail) use ($actor, $now) {
            ShadowAudit::insert('autoheal_corrections', [
                'target_table' => $table, 'target_id' => $target->id, 'object_id' => $target->object_id ?? null,
                'correction_type' => self::CORRECTION, 'detail' => json_encode($detail), 'actor' => $actor,
                'created_at' => $now,
            ], $actor);
        };
        $record('autoheal_root_events', $event, [
            'reason' => 'no_agent_instance_deployed', 'rule' => 'instance_dead_rounds', 'members' => $members,
        ]);
        ShadowAudit::update('autoheal_root_events', (int) $event->id, ['status' => 'CORRECTED'], $actor);

        foreach ($transactions as $tx) {
            $result = ['corrected' => true, 'correction' => self::CORRECTION];
            ShadowAudit::update('autoheal_sim_transactions', (int) $tx->id, [
                'status' => 'CORRECTED', 'result' => json_encode($result), 'updated_at' => $now,
            ], $actor);
            $record('autoheal_sim_transactions', $tx, $result + ['root_event_id' => $event->id]);
        }

        foreach ($states as $state) {
            $detail = ['correction' => self::CORRECTION, 'root_event_id' => $event->id];
            ShadowAudit::update('autoheal_health_states', (int) $state->id, [
                'health_state' => 'UNKNOWN', 'fault_domain' => null, 'root_event_id' => null,
                'state_since' => $now, 'version' => (int) $state->version + 1, 'updated_at' => $now,
            ], $actor);
            ShadowAudit::insert('autoheal_evaluations', [
                'object_id' => $state->object_id, 'from_state' => $state->health_state, 'to_state' => 'UNKNOWN',
                'rule' => 'sc02_correction', 'evidence' => json_encode($detail), 'evaluated_at' => $now,
            ], $actor);
            $record('autoheal_health_states', $state, $detail);
        }
    }
}
