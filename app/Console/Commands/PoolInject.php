<?php
namespace App\Console\Commands;
use App\Models\PoolLabel;
use App\Services\Pool\PoolIssuanceGuard;
use App\Services\Pool\Sentinel\SentinelSignal;
use App\Services\Pool\SentinelSignalIngestor;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Inject simulated sentinel signals for one label and read back label state + issuance-guard result, with wall-clock timing of the final round. */
class PoolInject extends Command
{
    protected $signature = 'pool:inject {fqdn} {--verdict=CONFIRMED} {--rounds=1} {--offset-min=0} {--round-prefix=e2e}';
    protected $description = 'Inject simulated sentinel signals and read back state/guard with timing';
    public function handle(SentinelSignalIngestor $ingestor, PoolIssuanceGuard $guard): int
    {
        $fqdn = $this->argument('fqdn');
        $before = $guard->isIssuable($fqdn);
        $result = null; $elapsedMs = 0.0;
        for ($i = 1; $i <= (int) $this->option('rounds'); $i++) {
            $at = CarbonImmutable::now()->addMinutes((int) $this->option('offset-min'));
            $signal = new SentinelSignal($fqdn, $this->option('verdict'), $this->option('round-prefix') . '-' . $at->format('YmdHis') . "-r{$i}", $at);
            $t0 = microtime(true);
            $result = $ingestor->ingest($signal);
            $elapsedMs = (microtime(true) - $t0) * 1000;
        }
        $label = PoolLabel::query()->where('fqdn', $fqdn)->first();
        $after = $guard->isIssuable($fqdn);
        $this->info(sprintf('fqdn=%s verdict=%s rounds=%s result=%s state=%s guard_before=%s guard_after=%s final_round_ms=%.1f',
            $fqdn, $this->option('verdict'), $this->option('rounds'), $result, $label?->state ?? 'UNKNOWN',
            $before ? 'true' : 'false', $after ? 'true' : 'false', $elapsedMs));
        return self::SUCCESS;
    }
}
