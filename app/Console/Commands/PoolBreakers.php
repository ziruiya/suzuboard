<?php
namespace App\Console\Commands;
use App\Models\PoolCircuitBreaker;
use App\Services\Pool\CircuitBreakerService;
use Illuminate\Console\Command;

class PoolBreakers extends Command
{
    protected $signature = 'pool:breakers';
    protected $description = 'List pool circuit breakers and their release state';
    public function handle(): int
    {
        foreach (PoolCircuitBreaker::query()->orderBy('id')->get() as $b) {
            $this->line("breaker id={$b->id} scope={$b->scope_type}/" . ($b->scope_id ?? '-') . " reason={$b->reason} tripped_at={$b->tripped_at} released_at=" . ($b->released_at ?? 'NULL') . ' detail=' . json_encode($b->detail));
        }
        return self::SUCCESS;
    }
}
