<?php

namespace Tests\Feature\Machine;

use App\Http\Controllers\V2\Admin\MachineFulfillmentController;
use App\Models\MachineFulfillment;
use App\Models\MachineFulfillmentLog;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\Machine\MachineFulfillmentService;

class Plan7ReclaimEvidenceGateTest extends MachineTestCase
{
    private function reclaimPending(): MachineFulfillment
    {
        $fulfillment = $this->deliverFor($this->makeUser());
        $fulfillment->status = MachineFulfillment::STATUS_RECLAIM_PENDING;
        $fulfillment->reclaim_checklist = [
            'entitlement_stopped' => ['done' => true],
            'retention_elapsed' => ['done' => true],
        ];
        $fulfillment->save();
        return $fulfillment->fresh();
    }

    private function evidence(): array
    {
        return [
            'vendor_name' => 'TestVendor',
            'vendor_instance_id' => 'ins-001',
            'disposal_action' => 'destroyed',
            'disposal_confirmed_at' => '2026-12-01 09:00:00',
            'fee_action' => 'auto_renew_cancelled',
            'fee_note' => '',
            'disposal_evidence_ref' => 'ticket://DISPOSE-123',
        ];
    }

    private function revokeAccess(MachineFulfillment $fulfillment): MachineFulfillment
    {
        $revoked = app(MachineFulfillmentService::class)->reclaimStep(
            $fulfillment,
            'token_and_grants_revoked',
            7,
            null
        );
        return app(MachineFulfillmentService::class)->recordLegacyAccessVerification(
            $revoked,
            $this->legacyVerification($revoked),
            7
        );
    }

    private function legacyVerification(MachineFulfillment $fulfillment, ?string $checkedAt = null): array
    {
        $results = [];
        foreach ($fulfillment->nodeIds() as $nodeId) {
            $results[(string) $nodeId] = 'denied';
        }
        return [
            'checked_at' => $checkedAt ?? now()->toDateTimeString(),
            'method' => 'admin-panel-audit',
            'access_evidence_ref' => 'ticket://legacy-access-123',
            'results' => $results,
        ];
    }

    public function test_vps_step_requires_complete_vendor_and_fee_evidence(): void
    {
        $fulfillment = $this->revokeAccess($this->reclaimPending());
        $service = app(MachineFulfillmentService::class);
        $all = $this->evidence();

        foreach (array_keys($all) as $field) {
            $incomplete = $all;
            unset($incomplete[$field]);
            try {
                $service->reclaimStep($fulfillment->fresh(), 'vps_confirmed_stopped', 7, null, $incomplete);
                $this->fail("missing {$field} must be rejected");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($field, $e->getMessage());
            }
            $this->assertEmpty($fulfillment->fresh()->reclaim_checklist['vps_confirmed_stopped'] ?? null);
        }
    }

    public function test_vps_step_without_evidence_does_not_advance(): void
    {
        $fulfillment = $this->revokeAccess($this->reclaimPending());
        try {
            app(MachineFulfillmentService::class)->reclaimStep($fulfillment, 'vps_confirmed_stopped');
            $this->fail('VPS stop evidence is required');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('vendor_name', $e->getMessage());
        }
        $this->assertSame(MachineFulfillment::STATUS_RECLAIM_PENDING, $fulfillment->fresh()->status);
        $this->assertArrayNotHasKey('vps_confirmed_stopped', $fulfillment->fresh()->reclaim_checklist);
    }

    public function test_token_step_records_subscription_revocation_and_token_facts(): void
    {
        $fulfillment = $this->revokeAccess($this->reclaimPending());
        $evidence = $fulfillment->reclaim_checklist['_evidence'];

        // DB-06 golden: after the token step, the still-missing evidence
        // keys are pinned literally (was array_slice of the model's own
        // RECLAIM_EVIDENCE_KEYS constant, which drifts with the code).
        $this->assertSame(
            ['f02e_vendor_disposal', 'f02f_fee_termination', 'f02g_vendor_record'],
            app(MachineFulfillmentService::class)->missingReclaimEvidence($fulfillment)
        );
        $this->assertSame($fulfillment->nodeIds(), $evidence['f02a_subscription_excluded']['node_ids']);
        $this->assertSame([], $evidence['f02a_subscription_excluded']['available_node_ids']);
        $this->assertTrue($evidence['f02a_subscription_excluded']['verified']);
        $this->assertSame((int) $fulfillment->machine_id, (int) $evidence['f02c_token_rotated']['machine_id']);
        $this->assertTrue($evidence['f02c_token_rotated']['token_rotated']);
        $this->assertSame((int) $fulfillment->group_id, (int) $evidence['f02d_grants_cleaned']['group_id']);
        $this->assertFalse($evidence['f02b_legacy_access_revoked']['checked_facts']['machine_is_active']);
        $this->assertTrue($evidence['f02b_legacy_access_revoked']['checked_facts']['token_rotated']);
        foreach ($evidence['f02b_legacy_access_revoked']['checked_facts']['nodes'] as $facts) {
            $this->assertFalse($facts['enabled']);
            $this->assertFalse($facts['show']);
        }
    }

    public function test_reclaim_checklist_stores_only_token_fingerprint_and_checks_rotation(): void
    {
        $fulfillment = $this->reclaimPending();
        $machine = ServerMachine::findOrFail($fulfillment->machine_id);
        $oldToken = $machine->token;
        $fulfillment = app(MachineFulfillmentService::class)->reclaimStep(
            $fulfillment,
            'token_and_grants_revoked',
            7
        );

        $checklistJson = json_encode($fulfillment->reclaim_checklist, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($oldToken, $checklistJson);
        $this->assertSame(
            hash('sha256', $oldToken),
            $fulfillment->reclaim_checklist['_evidence']['_revocation']['pre_revocation_token_hash']
        );

        $verified = app(MachineFulfillmentService::class)->recordLegacyAccessVerification(
            $fulfillment,
            $this->legacyVerification($fulfillment),
            7
        );
        $this->assertTrue($verified->reclaim_checklist['_evidence']['f02b_legacy_access_revoked']['checked_facts']['token_rotated']);
    }

    public function test_admin_detail_redacts_legacy_plaintext_revocation_token(): void
    {
        $fulfillment = $this->reclaimPending();
        $legacyToken = 'fixture-legacy-token-' . bin2hex(random_bytes(8));
        $checklist = $fulfillment->reclaim_checklist;
        $checklist['_evidence']['_revocation'] = ['pre_revocation_token' => $legacyToken];
        $fulfillment->reclaim_checklist = $checklist;
        $fulfillment->save();

        // DB-08: the redaction is now verified through the real admin
        // detail endpoint (route + 'admin' middleware + response
        // assembly), not by reflecting into the private method.
        \Laravel\Sanctum\Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
        $response = $this->getJson($this->adminPath('/suzu/machine-fulfillment/' . $fulfillment->id));
        $response->assertOk();
        $json = $response->getContent();
        $output = $response->json('data.reclaim_checklist');

        $this->assertStringNotContainsString($legacyToken, $json);
        $this->assertSame(
            hash('sha256', $legacyToken),
            $output['_evidence']['_revocation']['pre_revocation_token_hash']
        );
    }

    public function test_machine_fulfillment_detail_route_rejects_anonymous_and_non_admin(): void
    {
        $fulfillment = $this->reclaimPending();
        $url = $this->adminPath('/suzu/machine-fulfillment/' . $fulfillment->id);
        $this->getJson($url)->assertForbidden();
        \Laravel\Sanctum\Sanctum::actingAs($this->makeUser());
        $this->getJson($url)->assertForbidden();
    }

    private function adminPath(string $path): string
    {
        // MachineTestCase rotates config(app.key) after the routes were
        // registered, so the secure_path segment must be read back from
        // the route table rather than recomputed from the current key.
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            if (preg_match('#^api/v2/([^/]+)/config/fetch$#', $route->uri(), $m)) {
                return '/api/v2/' . $m[1] . $path;
            }
        }
        return '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        ) . $path;
    }


    public function test_legacy_access_verification_rejects_future_checked_at(): void
    {
        $fulfillment = $this->reclaimPending();
        $fulfillment = app(MachineFulfillmentService::class)->reclaimStep(
            $fulfillment,
            'token_and_grants_revoked',
            7
        );

        try {
            app(MachineFulfillmentService::class)->recordLegacyAccessVerification(
                $fulfillment,
                $this->legacyVerification($fulfillment, now()->addMinute()->toDateTimeString()),
                7
            );
            $this->fail('future verification timestamps must be rejected');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('future', $e->getMessage());
        }
    }

    public function test_legacy_access_verification_rejects_unchanged_token(): void
    {
        $fulfillment = $this->reclaimPending();
        $machine = ServerMachine::findOrFail($fulfillment->machine_id);
        $token = 'fixture-access-token-' . bin2hex(random_bytes(8));
        $machine->token = $token;
        $machine->is_active = false;
        $machine->save();
        Server::query()->whereIn('id', $fulfillment->nodeIds())->update([
            'enabled' => false,
            'show' => false,
        ]);
        $checklist = $fulfillment->reclaim_checklist;
        $checklist['_evidence'] = [
            '_revocation' => [
                'revoked_at' => now()->subMinute()->toDateTimeString(),
                'machine_id' => (int) $machine->id,
                'pre_revocation_token_hash' => hash('sha256', $token),
            ],
            'f02c_token_rotated' => [
                'machine_id' => (int) $machine->id,
                'token_rotated' => true,
            ],
        ];
        $fulfillment->reclaim_checklist = $checklist;
        $fulfillment->save();
        $verification = $this->legacyVerification($fulfillment);

        $this->assertSame($token, ServerMachine::query()->useWritePdo()->findOrFail($machine->id)->token);
        $this->assertSame(
            hash('sha256', $token),
            $fulfillment->fresh()->reclaim_checklist['_evidence']['_revocation']['pre_revocation_token_hash']
        );
        $this->assertTrue($fulfillment->fresh()->reclaim_checklist['_evidence']['f02c_token_rotated']['token_rotated']);

        try {
            app(MachineFulfillmentService::class)->recordLegacyAccessVerification(
                $fulfillment->fresh(),
                $verification,
                7
            );
            $this->fail('verification must reject a token that was not rotated');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('token rotation', $e->getMessage());
        }
        $this->assertArrayNotHasKey(
            'f02b_legacy_access_revoked',
            $fulfillment->fresh()->reclaim_checklist['_evidence']
        );

        $machine->token = $token . '-rotated';
        $machine->save();
        $verified = app(MachineFulfillmentService::class)->recordLegacyAccessVerification(
            $fulfillment->fresh(),
            $verification,
            7
        );
        $this->assertArrayHasKey(
            'f02b_legacy_access_revoked',
            $verified->reclaim_checklist['_evidence']
        );
        $this->assertTrue(
            $verified->reclaim_checklist['_evidence']['f02b_legacy_access_revoked']['checked_facts']['token_rotated']
        );
    }

    public function test_legacy_access_verification_rejects_revocation_bound_to_another_machine(): void
    {
        $fulfillment = $this->reclaimPending();
        $fulfillment = app(MachineFulfillmentService::class)->reclaimStep(
            $fulfillment,
            'token_and_grants_revoked',
            7
        );
        $checklist = $fulfillment->reclaim_checklist;
        $checklist['_evidence']['_revocation']['machine_id'] = (int) $fulfillment->machine_id + 1;
        $fulfillment->reclaim_checklist = $checklist;
        $fulfillment->save();

        try {
            app(MachineFulfillmentService::class)->recordLegacyAccessVerification(
                $fulfillment->fresh(),
                $this->legacyVerification($fulfillment),
                7
            );
            $this->fail('verification must reject mismatched revocation binding');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('machine binding mismatch', $e->getMessage());
        }
    }

    public function test_final_reclaim_rejects_f02b_with_invalid_time_window(): void
    {
        $fulfillment = $this->revokeAccess($this->reclaimPending());
        $checklist = $fulfillment->reclaim_checklist;
        $checklist['_evidence']['f02b_legacy_access_revoked']['verification']['checked_at']
            = now()->addMinute()->toDateTimeString();
        $fulfillment->reclaim_checklist = $checklist;
        $fulfillment->save();
        app(MachineFulfillmentService::class)->reclaimStep(
            $fulfillment->fresh(),
            'vps_confirmed_stopped',
            7,
            null,
            $this->evidence()
        );

        try {
            app(MachineFulfillmentService::class)->reclaimStep(
                $fulfillment->fresh(),
                'reclaim_recorded',
                7
            );
            $this->fail('final reclaim must reject an invalid f02b time window');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('invalid reclaim evidence: f02b', $e->getMessage());
        }
    }

    public function test_reclaim_recorded_cannot_skip_automated_revocation_evidence(): void
    {
        $fulfillment = $this->reclaimPending();
        try {
            app(MachineFulfillmentService::class)->reclaimStep($fulfillment, 'reclaim_recorded');
            $this->fail('reclaim must require every evidence item');
        } catch (\InvalidArgumentException $e) {
            foreach (array_slice(MachineFulfillment::RECLAIM_EVIDENCE_KEYS, 0, 4) as $key) {
                $this->assertStringContainsString($key, $e->getMessage());
            }
        }
        $this->assertSame(MachineFulfillment::STATUS_RECLAIM_PENDING, $fulfillment->fresh()->status);
    }

    public function test_stopped_disposal_is_preserved_and_complete_reclaim_clears_user_pointer(): void
    {
        $fulfillment = $this->revokeAccess($this->reclaimPending());
        $evidence = $this->evidence();
        $evidence['disposal_action'] = 'stopped';
        app(MachineFulfillmentService::class)->reclaimStep(
            $fulfillment,
            'vps_confirmed_stopped',
            7,
            null,
            $evidence
        );
        $fulfillment = $fulfillment->fresh();
        $this->assertSame(
            'stopped',
            $fulfillment->reclaim_checklist['_evidence']['f02e_vendor_disposal']['disposal_action']
        );
        app(MachineFulfillmentService::class)->reclaimStep($fulfillment, 'reclaim_recorded', 7);
        $this->assertSame(MachineFulfillment::STATUS_RECLAIMED, $fulfillment->fresh()->status);
        $this->assertNull(User::findOrFail($fulfillment->user_id)->machine_fulfillment_id);
        $this->assertTrue(MachineFulfillmentLog::where('fulfillment_id', $fulfillment->id)
            ->where('event', 'fulfillment.reclaimed')->exists());
    }
}
