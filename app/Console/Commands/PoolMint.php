<?php
namespace App\Console\Commands;
use App\Models\PoolParentDomain;
use App\Services\Pool\ReplenishmentService;
use Illuminate\Console\Command;

/** Mint N labels into RESERVE for a parent domain (creates the domain row on first use). E2E/ops tool; no public endpoint exists by design. */
class PoolMint extends Command
{
    protected $signature = 'pool:mint {domain} {--count=18} {--role=IN_USE}';
    protected $description = 'Mint pool labels into RESERVE for a parent domain';
    public function handle(ReplenishmentService $service): int
    {
        $name = $this->argument('domain');
        $domain = PoolParentDomain::firstOrCreate(['domain' => $name], [
            'tld' => substr($name, strpos($name, '.') + 1),
            'registrar' => 'e2e-test', 'dns_provider' => 'cloudflare',
            'role' => $this->option('role'), 'enabled' => true,
        ]);
        $count = (int) $this->option('count');
        $minted = $service->forceMint($domain, $count);
        foreach ($minted as $label) { $this->line($label->fqdn . ' ' . $label->state); }
        $this->info("domain {$name} id={$domain->id} minted={$count} reserve_total=" . $domain->reserveLabels()->count());
        return self::SUCCESS;
    }
}
