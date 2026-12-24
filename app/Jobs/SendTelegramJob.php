<?php

namespace App\Jobs;

use App\Services\TelegramService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendTelegramJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $telegramId;
    protected $text;

    public $tries = 3;
    public $timeout = 10;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct(int $telegramId, string $text)
    {
        $this->onQueue('send_telegram');
        $this->telegramId = $telegramId;
        $this->text = $text;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $telegramService = new TelegramService();
        try {
            $telegramService->sendMessage($this->telegramId, $this->text, 'markdown');
        } catch (\Throwable $e) {
            // R2-P3-056 (F-P-12-16): Telegram deterministically rejects
            // malformed markdown (unescaped '_', '*', '`' in arbitrary
            // business text); retrying the identical payload 3 times can
            // never succeed. Fall back to a plain-text send so the
            // notification is delivered instead of lost.
            $telegramService->sendMessage($this->telegramId, $this->text, '');
        }
    }
}
