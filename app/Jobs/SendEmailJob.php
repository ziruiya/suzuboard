<?php

namespace App\Jobs;

use App\Services\MailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $params;

    public $tries = 3;
    public $timeout = 60;
    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($params, $queue = 'send_email')
    {
        $this->onQueue($queue);
        // R2-P3-056 (F-P-12-15): the job payload is serialised verbatim
        // into the queue backend (jobs table / Redis), so its read surface
        // is the read surface of every secret it carries. Strip credential
        // material the mail pipeline never reads: MailService::sendEmail
        // consumes only email/subject/template_name/template_value/
        // event_key, and template values legitimately carry the verify
        // code / login link the mail exists to deliver — but no caller may
        // smuggle unrelated secrets (passwords, tokens, auth data) into
        // the persisted payload through extra keys.
        if (is_array($params)) {
            $params = array_intersect_key($params, array_flip([
                'email', 'subject', 'template_name', 'template_value', 'event_key',
            ]));
            if (isset($params['template_value']) && is_array($params['template_value'])) {
                $params['template_value'] = array_diff_key($params['template_value'], array_flip([
                    'password', 'token', 'auth_data', 'authorization', 'secret', 'api_key',
                ]));
            }
        }
        $this->params = $params;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $mailLog = MailService::sendEmail($this->params);
        // R2-P3-056 (F-P-12-14): tolerate a null / non-array / error-less
        // result instead of dying on an undefined key (which bypassed the
        // release-with-backoff below entirely). Anything that is not an
        // explicit success record is treated as a send failure.
        // 2026-12-29 mailfix: a success record carries error === null;
        // the previous ($mailLog['error'] ?? true) read null as true and
        // released every successful send back onto the queue until it
        // exhausted its attempts into failed_jobs. Only a non-empty
        // error string (or a non-array result) counts as a failure.
        if (!is_array($mailLog) || !empty($mailLog['error'])) {
            $this->release(30 * max(1, $this->attempts())); //发送失败将触发重试（带退避延迟，避免瞬间耗尽重试次数）
        }
    }
}
