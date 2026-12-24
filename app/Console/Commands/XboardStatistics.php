<?php

namespace App\Console\Commands;

use App\Services\StatisticalService;
use Illuminate\Console\Command;
use App\Models\Stat;
use Illuminate\Support\Facades\Log;

class XboardStatistics extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'xboard:statistics';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '统计任务';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle(): int
    {
        $startAt = microtime(true);
        // F-P-03-30: never lift the memory ceiling unconditionally on a
        // production host; keep the configured limit and only raise it
        // to a bounded 512M when the configured value is lower.
        $currentBytes = self::iniSizeToBytes(ini_get('memory_limit'));
        if ($currentBytes >= 0 && $currentBytes < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }
        $ok = $this->stat();
        info('统计任务执行完毕。耗时:' . (microtime(true) - $startAt));
        return $ok ? self::SUCCESS : self::FAILURE;
    }


    /** Parse a PHP ini size shorthand ('512M', '1G', '-1') into bytes; -1 = unlimited. */
    private static function iniSizeToBytes(string|false $value): int
    {
        if ($value === false) {
            return -1;
        }
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int) $value;
        return match (strtoupper(substr($value, -1))) {
            'G' => $number * 1024 * 1024 * 1024,
            'M' => $number * 1024 * 1024,
            'K' => $number * 1024,
            default => $number,
        };
    }

    private function stat(): bool
    {
        try {
            $endAt = strtotime(date('Y-m-d'));
            $startAt = strtotime('-1 day', $endAt);
            $statisticalService = new StatisticalService();
            $statisticalService->setStartAt($startAt);
            $statisticalService->setEndAt($endAt);
            $data = $statisticalService->generateStatData();
            $data['record_at'] = $startAt;
            $data['record_type'] = 'd';
            $statistic = Stat::where('record_at', $startAt)
                ->where('record_type', 'd')
                ->first();
            if ($statistic) {
                $statistic->update($data);
                return true;
            }
            Stat::create($data);
            return true;
        } catch (\Throwable $e) {
            Log::error($e->getMessage(), ['exception' => $e]);
            return false;
        }
    }
}
