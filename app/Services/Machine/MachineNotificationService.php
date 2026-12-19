<?php

namespace App\Services\Machine;

use App\Models\MachineFulfillment;
use App\Models\User;
use App\Services\MailService;
use Illuminate\Support\Facades\Log;

/**
 * Customer-facing notices for the dedicated-VPS plan, drafted from the
 * finalised §3.3 rules as amended by D08: the overdue notice offers
 * exactly two choices — keep waiting for the original region, or switch
 * free of charge to another region that can be supplied. No notice in
 * this flow ever mentions a refund, and no code path here creates one.
 * Mail failures are logged, never allowed to break the state machine.
 */
class MachineNotificationService
{
    public function overdueNotice(MachineFulfillment $f): void
    {
        $this->send($f, 'machine_overdue_3h');
    }

    public function contractOverdueNotice(MachineFulfillment $f): void
    {
        $this->send($f, 'machine_overdue_72h');
    }

    public function progressUpdate(MachineFulfillment $f): void
    {
        $this->send($f, 'machine_progress');
    }

    public function delivered(MachineFulfillment $f): void
    {
        $this->send($f, 'machine_delivered');
    }

    /**
     * F2-E / M-1: subjects and body copy live in MailEventRegistry;
     * region_name / status travel as structured variables, the copy
     * text itself is rendered from the registry with those variables.
     * Contract wording (72-hour deadline, no-refund policy) is carried
     * over verbatim in the registry, only structurally moved.
     */
    private function send(MachineFulfillment $f, string $eventKey): void
    {
        try {
            $user = User::find($f->user_id);
            if (!$user || !$user->email) {
                return;
            }
            $vars = [
                'region_name' => (string) $f->region_name,
                'status' => (string) $f->status,
            ];
            MailService::sendEmail([
                'email' => $user->email,
                'event_key' => $eventKey,
                'template_name' => 'machine',
                'template_value' => [
                    'name' => admin_setting('app_name', 'XBoard'),
                    'url' => admin_setting('app_url'),
                    'heading' => \App\Services\MailEventRegistry::get($eventKey)['subject_zh'] ?? '独享整机通知',
                    'heading_en' => \App\Services\MailEventRegistry::get($eventKey)['subject_en'] ?? 'Dedicated Machine Notice',
                    'region_name' => $vars['region_name'],
                    'status' => $vars['status'],
                    'content' => \App\Services\MailEventRegistry::contentFor($eventKey, 'zh', $vars),
                    'content_en' => \App\Services\MailEventRegistry::contentFor($eventKey, 'en', $vars),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('machine fulfilment mail failed', [
                'fulfillment_id' => $f->id,
                'event_key' => $eventKey,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
