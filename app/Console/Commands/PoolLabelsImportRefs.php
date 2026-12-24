<?php
namespace App\Console\Commands;
use App\Models\PoolLabel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Import DNS record refs produced by the external DNS writer back into the registry. Input JSON: [{"fqdn": "...", "cf_record_id": "..."}] */
class PoolLabelsImportRefs extends Command
{
    protected $signature = 'pool:labels-import-refs {file}';
    protected $description = 'Import DNS record refs (cf:<id>) into pool_labels.dns_record_ref';
    public function handle(): int
    {
        $rows = json_decode(file_get_contents($this->argument('file')), true) ?: [];
        // F-P-02-22: validate every row before writing anything. A bad
        // row used to raise undefined-key warnings and write 'cf:'
        // residue; a mid-file failure left a half-imported set whose
        // count did not match the database. Now: any invalid row
        // refuses the whole import, and the writes run in one
        // transaction so the reported count is the committed count.
        foreach ($rows as $i => $row) {
            if (!is_array($row)
                || !isset($row['fqdn']) || !is_string($row['fqdn']) || $row['fqdn'] === ''
                || !isset($row['cf_record_id']) || (string) $row['cf_record_id'] === '') {
                $this->error("pool:labels-import-refs: row {$i} is missing a non-empty fqdn or cf_record_id; nothing imported");
                return self::FAILURE;
            }
        }
        $updated = DB::transaction(function () use ($rows) {
            $updated = 0;
            foreach ($rows as $row) {
                $n = PoolLabel::query()->where('fqdn', $row['fqdn'])->update(['dns_record_ref' => 'cf:' . $row['cf_record_id']]);
                $updated += $n;
            }
            return $updated;
        });
        $this->info("refs_imported={$updated} of " . count($rows));
        return self::SUCCESS;
    }
}
