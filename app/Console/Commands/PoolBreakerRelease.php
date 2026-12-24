<?php
namespace App\Console\Commands;
use App\Models\PoolCircuitBreaker;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Services\Pool\CircuitBreakerService;
use Illuminate\Console\Command;

/** Manual release of a tripped breaker (admin action; verdict: freeze turns to manual, release restores automatic retirement). */
class PoolBreakerRelease extends Command
{
    protected $signature = 'pool:breaker-release {id} {--admin=}';
    protected $description = 'Manually release a tripped pool circuit breaker';
    public function handle(CircuitBreakerService $breakers): int
    {
        // Filing-11 (chief review): the releasing admin id must be
        // given explicitly; a defaulted id would let the audit trail
        // be written under someone else's name.
        $admin = $this->option('admin');
        if ($admin === null || $admin === '' || (int) $admin <= 0) {
            $this->error('pool:breaker-release requires an explicit --admin=<id> (no default).');
            return self::FAILURE;
        }
        // F-P-02-16: an unknown id is an operator error, not a crash;
        // report it cleanly with a FAILURE exit code.
        try {
            $b = PoolCircuitBreaker::findOrFail((int) $this->argument('id'));
        } catch (ModelNotFoundException) {
            $this->error('pool:breaker-release: no circuit breaker with id=' . (int) $this->argument('id'));
            return self::FAILURE;
        }
        $breakers->release($b, (int) $admin);
        $this->info("breaker id={$b->id} released_at={$b->released_at} released_by={$b->released_by} frozen_now=" . ($breakers->isFrozen($b->scope_id) ? 'true' : 'false'));
        return self::SUCCESS;
    }
}
