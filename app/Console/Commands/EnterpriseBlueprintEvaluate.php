<?php

namespace App\Console\Commands;

use App\Services\Enterprise\EnterpriseBlueprintAlertService;
use Illuminate\Console\Command;

class EnterpriseBlueprintEvaluate extends Command
{
    protected $signature = 'enterprise:blueprint-evaluate {--dry-run} {--purpose=}';

    protected $description = 'Evaluate enterprise blueprint evidence and reconcile purpose alerts';

    public function handle(EnterpriseBlueprintAlertService $alerts): int
    {
        $purpose = $this->option('purpose');
        if ($purpose !== null && filter_var($purpose, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error('--purpose must be a positive purpose ID.');
            return self::INVALID;
        }

        $exit = self::SUCCESS;
        foreach ($alerts->evaluateAlerts((bool) $this->option('dry-run'), $purpose === null ? null : (int) $purpose) as $result) {
            $verdict = $result['verdict'] ?? 'UNKNOWN';
            $this->line('#' . ($result['purpose_id'] ?? '?') . ' ' . ($result['code'] ?? 'UNKNOWN') . ' ' . $verdict . ' ' . ($result['action'] ?? ''));
            if (($result['action'] ?? null) === 'ERROR') {
                $this->error((string) ($result['error'] ?? ''));
                $exit = self::FAILURE;
            }
        }
        return $exit;
    }
}
