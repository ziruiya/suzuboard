<?php

namespace Tests\Feature\Mail;

use App\Models\MailLog;
use App\Services\MailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Regression test for the MailService mail-log latent leak:
 * sendEmail() used to put 'config' => config('mail') (which contains the
 * SMTP password) into the payload handed to MailLog::create() and into
 * its own return value. The v2_mail_log table has no config column today,
 * so the key was silently discarded, but any future migration adding
 * that column would have started persisting the full mail config
 * (including the SMTP password) on every send.
 */
class MailLogConfigLeakTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        // Same Setting/Redis workaround as MachineTestCase: the test
        // environment has no Redis, back the hardcoded store by array.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    public function test_mail_log_payload_and_return_value_contain_no_mail_config(): void
    {
        $secret = 'sentinel-smtp-password-do-not-log';
        config()->set('mail.password', $secret);
        config()->set('mail.mailers.smtp.password', $secret);

        $createPayload = null;
        MailLog::creating(function (MailLog $model) use (&$createPayload) {
            $createPayload = $model->getAttributes();
        });

        $log = MailService::sendEmail([
            'email' => 'recipient@example.com',
            'subject' => 'config leak regression probe',
            'template_name' => 'notify',
            'template_value' => [
                'name' => 'XBoard',
                'content' => 'probe body',
                'url' => 'https://example.com',
            ],
        ]);

        // The payload handed to MailLog::create() must not carry the
        // mail config (nor the SMTP password anywhere inside it).
        $this->assertNotNull($createPayload, 'MailLog::create() was not called');
        $this->assertArrayNotHasKey('config', $createPayload);
        $this->assertStringNotContainsString($secret, (string) json_encode($createPayload));

        // sendEmail() returns the same $log array; callers
        // (e.g. ConfigController::testSendMail) expose it in an API
        // response, so it must be clean as well.
        $this->assertArrayNotHasKey('config', $log);
        $this->assertStringNotContainsString($secret, (string) json_encode($log));

        // The legitimate log fields still land in the table.
        $this->assertSame('recipient@example.com', $log['email']);
        $this->assertTrue(
            MailLog::where('email', 'recipient@example.com')
                ->where('subject', 'config leak regression probe')
                ->exists()
        );

        // F-TP-10-20: read the persisted row back; the secret must not
        // have reached storage through any column or post-create hook.
        $persisted = MailLog::where('email', 'recipient@example.com')
            ->where('subject', 'config leak regression probe')
            ->firstOrFail();
        $this->assertArrayNotHasKey('config', $persisted->getAttributes());
        $this->assertStringNotContainsString($secret, (string) json_encode($persisted->getAttributes()));
    }
}
