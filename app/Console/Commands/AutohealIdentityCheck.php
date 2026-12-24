<?php

namespace App\Console\Commands;

use App\Services\Autoheal\RuntimeIdentityCheck;
use App\Services\Autoheal\ShadowAudit;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * P-09 dedicated identity check (WS-P09EVID).
 *
 * Runs RuntimeIdentityCheck and records the verdict as its own
 * system-check row (check_name p09_dedicated_identity) so the
 * deployment step can evidence GRANT-01/GRANT-02 without touching
 * SystemChecks (WS-ENGINE territory). Exit code is non-zero unless
 * the dedicated identity verifies ok, so deploy pipelines fail closed.
 */
class AutohealIdentityCheck extends Command
{
    protected $signature = 'autoheal:p09-identity-check {--no-record : do not write a system_checks row}';

    protected $description = 'Verify AUTOHEAL runs as the dedicated least-privilege DB identity (P-09)';

    public function handle(): int
    {
        $result = (new RuntimeIdentityCheck())->verify();
        $this->line(json_encode($result, JSON_UNESCAPED_SLASHES));

        if (!$this->option('no-record')) {
            try {
                ShadowAudit::insert('autoheal_system_checks', [
                    'check_name' => 'p09_dedicated_identity',
                    'status' => $result['status'] === RuntimeIdentityCheck::STATUS_OK ? 'ok' : 'failed',
                    'detail' => json_encode($result['detail']),
                    'checked_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
                ], 'checks');
            } catch (\Throwable $e) {
                // The raw message can carry DB identity / connection
                // details (PDO errors); the console only gets the class,
                // the full exception stays in the application log.
                \Illuminate\Support\Facades\Log::warning('autoheal identity check: could not record check row', ['exception' => $e]);
                $this->warn('could not record check row: ' . $e::class);
            }
        }

        return $result['status'] === RuntimeIdentityCheck::STATUS_OK ? self::SUCCESS : self::FAILURE;
    }
}
