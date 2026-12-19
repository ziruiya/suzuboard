<?php
namespace App\Console\Commands;
use App\Models\PoolLabel;
use App\Models\PoolParentDomain;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PoolStatusCmd extends Command
{
    protected $signature = 'pool:status';
    protected $description = 'Read back pool registry counts per domain and state';
    public function handle(): int
    {
        foreach (PoolParentDomain::query()->orderBy('id')->get() as $d) {
            $counts = PoolLabel::query()->where('parent_domain_id', $d->id)->select('state', DB::raw('count(*) as c'))->groupBy('state')->pluck('c', 'state');
            $this->line("domain id={$d->id} {$d->domain} role={$d->role} " . $counts->map(fn ($c, $s) => "{$s}={$c}")->implode(' '));
        }
        return self::SUCCESS;
    }
}
