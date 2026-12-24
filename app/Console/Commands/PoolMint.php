<?php
namespace App\Console\Commands;
use App\Models\PoolParentDomain;
use App\Services\Pool\ReplenishmentService;
use Illuminate\Console\Command;

/** Mint N labels into RESERVE for a parent domain (creates the domain row on first use). E2E/ops tool; no public endpoint exists by design. */
class PoolMint extends Command
{
    protected $signature = 'pool:mint {domain} {--count=18} {--role=IN_USE} {--force : Run in production / skip the confirmation prompt (explicit opt-in)}';
    protected $description = 'Mint pool labels into RESERVE for a parent domain';
    public function handle(ReplenishmentService $service): int
    {
        $name = (string) $this->argument('domain');
        // F-P-02-23: minting creates an ENABLED parent-domain row and
        // issuable labels out of thin air - a mistyped domain in
        // production mints a live issuance domain. Validate the domain
        // shape and the role against the model's role whitelist, and
        // gate the write (production: --force required; interactive
        // runs elsewhere: confirm). Non-interactive non-production
        // runs (tests) proceed.
        if (!preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+\z/i', $name)) {
            $this->error("pool:mint refused: '{$name}' is not a valid parent domain name.");
            return self::FAILURE;
        }
        $roles = [PoolParentDomain::ROLE_IN_USE, PoolParentDomain::ROLE_HOT_SPARE, PoolParentDomain::ROLE_COLD_SPARE];
        if (!in_array($this->option('role'), $roles, true)) {
            $this->error('pool:mint refused: --role must be one of ' . implode(', ', $roles) . '.');
            return self::FAILURE;
        }
        if (!$this->option('force')) {
            if (app()->environment('production')) {
                $this->error('pool:mint creates an enabled issuance domain and is refused in production without --force.');
                return self::FAILURE;
            }
            if ($this->input->isInteractive() && stream_isatty(STDIN) && !$this->confirm("pool:mint will create/enable parent domain {$name} and mint labels into RESERVE. Continue?")) {
                $this->error('aborted: not confirmed.');
                return self::FAILURE;
            }
        }
        $domain = PoolParentDomain::firstOrCreate(['domain' => $name], [
            'tld' => substr($name, strpos($name, '.') + 1),
            // F-P-02-24: the registrar column is production data, not a
            // test marker; record the actual creation channel instead
            // of the former 'e2e-test' fingerprint value.
            'registrar' => 'console', 'dns_provider' => 'cloudflare',
            'role' => $this->option('role'), 'enabled' => true,
        ]);
        $count = (int) $this->option('count');
        $minted = $service->forceMint($domain, $count);
        foreach ($minted as $label) { $this->line($label->fqdn . ' ' . $label->state); }
        $this->info("domain {$name} id={$domain->id} minted={$count} reserve_total=" . $domain->reserveLabels()->count());
        return self::SUCCESS;
    }
}
