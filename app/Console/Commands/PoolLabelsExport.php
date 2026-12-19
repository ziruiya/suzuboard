<?php
namespace App\Console\Commands;
use App\Models\PoolLabel;
use Illuminate\Console\Command;

/** Export labels of one parent domain to JSON for the external DNS writer (tools/pool_dns_provision.py). */
class PoolLabelsExport extends Command
{
    protected $signature = 'pool:labels-export {domain} {file}';
    protected $description = 'Export pool labels (fqdn/state/dns_record_ref) to a JSON file';
    public function handle(): int
    {
        $rows = PoolLabel::query()->whereHas('parentDomain', fn ($q) => $q->where('domain', $this->argument('domain')))
            ->orderBy('id')->get(['label', 'fqdn', 'state', 'dns_record_ref'])
            ->map(fn ($l) => ['label' => $l->label, 'fqdn' => $l->fqdn, 'state' => $l->state, 'dns_record_ref' => $l->dns_record_ref])->all();
        file_put_contents($this->argument('file'), json_encode($rows, JSON_PRETTY_PRINT));
        $this->info('exported=' . count($rows) . ' file=' . $this->argument('file'));
        return self::SUCCESS;
    }
}
