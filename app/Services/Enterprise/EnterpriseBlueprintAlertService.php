<?php

namespace App\Services\Enterprise;

use App\Models\EnterpriseInventoryAlert as Alert;
use App\Models\EnterpriseInventoryLog;
use App\Models\EnterprisePurpose;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class EnterpriseBlueprintAlertService
{
    public function __construct(private EnterpriseBlueprintEvaluator $evaluator)
    {
    }

    public function evaluateAlerts(bool $dryRun = false, ?int $purposeId = null): array
    {
        $openPurposeIds = $this->openAlerts()->select('purpose_id');
        $purposes = EnterprisePurpose::query()
            ->where(fn (Builder $query) => $query->where('is_active', true)->orWhereIn('id', $openPurposeIds))
            ->when($purposeId !== null, fn (Builder $query) => $query->whereKey($purposeId))
            ->orderBy('id')->get();

        $results = [];
        foreach ($purposes as $purpose) {
            try {
                $result = $dryRun
                    ? $this->evaluatePurpose($purpose, true)
                    : DB::transaction(function () use ($purpose) {
                        // Serialize concurrent evaluations, including when no alert exists yet.
                        $locked = EnterprisePurpose::whereKey($purpose->id)->lockForUpdate()->firstOrFail();
                        return $this->evaluatePurpose($locked, false);
                    });
            } catch (\Throwable $error) {
                $result = ['verdict' => null, 'action' => 'ERROR', 'error' => $error->getMessage()];
            }
            $results[$purpose->id] = ['purpose_id' => (int) $purpose->id, 'code' => $purpose->code, ...$result];
        }
        return $results;
    }

    /** @return Builder<Alert> */
    private function openAlerts(): Builder
    {
        return Alert::whereNull('kit_id')
            ->where('alert_type', Alert::TYPE_BLUEPRINT_INCOMPLETE)
            ->where('status', Alert::STATUS_OPEN);
    }

    private function evaluatePurpose(EnterprisePurpose $purpose, bool $dryRun): array
    {
        $evaluation = $this->evaluator->evaluate($purpose);
        $structure = $evaluation['structure'];
        $verdict = $structure['verdict'];
        $reasons = $structure['reasons'];
        $query = $this->openAlerts()->where('purpose_id', $purpose->id)->orderBy('id');
        $alerts = ($dryRun ? $query : $query->lockForUpdate())->get();
        $summary = EnterpriseBlueprintEvaluator::summary($purpose, $structure);
        $complete = $verdict === EnterpriseBlueprintEvaluator::COMPLETE;
        $action = 'NONE';

        if ($alerts->isEmpty()) {
            if (!$complete && $purpose->is_active) {
                $action = 'RAISED';
                if (!$dryRun) {
                    Alert::raise($purpose->id, null, Alert::TYPE_BLUEPRINT_INCOMPLETE, $summary);
                }
            }
        } else {
            $action = $complete ? 'RESOLVED' : 'KEPT_OPEN';
            foreach ($alerts as $alert) {
                if ($dryRun) {
                    continue;
                }
                $detail = ['alert_id' => $alert->id, 'purpose_id' => $purpose->id, 'verdict' => $verdict, 'reasons' => $reasons];
                if ($complete) {
                    $alert->update(['status' => Alert::STATUS_RESOLVED, 'resolved_at' => now()]);
                    $this->audit('blueprint.alert_auto_resolved', $detail);
                } elseif ($summary !== $alert->message) {
                    $detail['old_message'] = $alert->message;
                    $alert->update(['message' => $summary]);
                    $this->audit('blueprint.alert_reason_changed', $detail);
                }
            }
        }

        // F-P-18-22: a dry run performs no raise/resolve writes, so its
        // action must read as a preview, never as an executed action.
        if ($dryRun) {
            $action = match ($action) {
                'RAISED' => 'WOULD_RAISE',
                'RESOLVED' => 'WOULD_RESOLVE',
                'KEPT_OPEN' => 'WOULD_KEEP_OPEN',
                default => $action,
            };
        }

        return ['verdict' => $verdict, 'reasons' => $reasons, 'action' => $action, 'dry_run' => $dryRun, 'replenishment_action' => $evaluation['eligibility']['allowed'] ? 'ELIGIBLE' : 'NONE'];
    }

    private function audit(string $event, array $detail): void
    {
        EnterpriseInventoryLog::record(null, $event, json_encode($detail, JSON_THROW_ON_ERROR), EnterpriseInventoryLog::ACTOR_SYSTEM);
    }
}
