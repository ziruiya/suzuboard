<?php
namespace App\Console\Commands;
use App\Models\PoolLabel;
use Illuminate\Console\Command;

/** Import DNS record refs produced by the external DNS writer back into the registry. Input JSON: [{"fqdn": "...", "cf_record_id": "..."}] */
class PoolLabelsImportRefs extends Command
{
    protected $signature = 'pool:labels-import-refs {file}';
    protected $description = 'Import DNS record refs (cf:<id>) into pool_labels.dns_record_ref';
    public function handle(): int
    {
        $rows = json_decode(file_get_contents($this->argument('file')), true) ?: [];
        $updated = 0;
        foreach ($rows as $row) {
            $n = PoolLabel::query()->where('fqdn', $row['fqdn'])->update(['dns_record_ref' => 'cf:' . $row['cf_record_id']]);
            $updated += $n;
        }
        $this->info("refs_imported={$updated} of " . count($rows));
        return self::SUCCESS;
    }
}
