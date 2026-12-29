<?php

namespace Tests\Feature\Mail;

use App\Jobs\SendEmailJob;
use App\Models\MailLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Regression test for the 2026-12-29 SendEmailJob success-check bug
 * (see hidden_files/mailfix-20261229/report.md):
 *
 * handle() decided failure with ($mailLog['error'] ?? true). A
 * successful send returns a mail-log record whose error is null, and
 * null ?? true is true in PHP — so every successfully sent mail was
 * released back onto the queue with backoff, delivered three times,
 * and finally landed in failed_jobs as MaxAttemptsExceeded.
 *
 * These tests pin the corrected semantics: only a non-array result or
 * a non-empty error string counts as a send failure. The success test
 * goes red if the condition is reverted to the ?? form.
 */
class SendEmailJobReleaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        // Same Setting/Redis workaround as MailLogConfigLeakTest: the
        // test environment has no Redis, back the hardcoded store by
        // array.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    /**
     * A SendEmailJob whose release()/attempts() are recorded instead of
     * touching a real queue backend, so handle()'s retry decision is
     * directly observable.
     */
    private function recordingJob(array $params)
    {
        return new class($params) extends SendEmailJob {
            /** @var int[] delays passed to release(), in call order */
            public array $releaseDelays = [];

            public function release($delay = 0)
            {
                $this->releaseDelays[] = $delay;
            }

            public function attempts()
            {
                return 1;
            }
        };
    }

    public function test_successful_send_is_not_released_for_retry(): void
    {
        $job = $this->recordingJob([
            'email' => 'recipient@example.com',
            'subject' => 'send success regression probe',
            'template_name' => 'notify',
            'template_value' => [
                'name' => 'XBoard',
                'content' => 'probe body',
                'url' => 'https://example.com',
            ],
        ]);

        $job->handle();

        $this->assertSame(
            [],
            $job->releaseDelays,
            'a successful send (mail log error === null) must not be released back onto the queue'
        );
        $log = MailLog::query()->latest('id')->first();
        $this->assertNotNull($log, 'the send must still write its mail log row');
        $this->assertEmpty($log->error);
    }

    public function test_failed_send_is_released_once_with_backoff(): void
    {
        $job = $this->recordingJob([
            'email' => 'recipient@example.com',
            'subject' => 'send failure regression probe',
            'template_name' => 'template-that-does-not-exist-xyz',
            'template_value' => ['content' => 'probe body'],
        ]);

        $job->handle();

        $this->assertSame(
            [30],
            $job->releaseDelays,
            'a failed send must be released exactly once with the 30s first-attempt backoff'
        );
        $log = MailLog::query()->latest('id')->first();
        $this->assertNotNull($log, 'the failed send must still write its mail log row');
        $this->assertNotEmpty($log->error);
    }
}
