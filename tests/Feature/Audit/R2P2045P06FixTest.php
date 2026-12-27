<?php

namespace Tests\Feature\Audit;

use App\Models\GiftCardCode;
use App\Models\Knowledge;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class R2P2045P06FixTest extends TestCase
{
    use RefreshDatabase;

    private string $admin;
    private User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        );
        $this->adminUser = User::forceCreate([
            'email' => 'r2p2045-admin@example.test', 'password' => 'fixture',
            'uuid' => 'r2p2045-admin', 'token' => 'r2p2045-admin', 'is_admin' => 1,
        ]);
        Sanctum::actingAs($this->adminUser);
        // Mac has no ext-redis; point the cache at the array store like
        // other panel tests do.
        config(['cache.default' => 'array']);
    }

    // ---------- F-P-06-02: updateCode status state machine + expires bounds ----------

    private function makeCode(int $status): GiftCardCode
    {
        return GiftCardCode::forceCreate([
            'template_id' => 1,
            'code' => 'GC' . strtoupper(bin2hex(random_bytes(6))),
            'batch_id' => 'batch-r2p2045',
            'status' => $status,
            'usage_count' => $status === GiftCardCode::STATUS_USED ? 1 : 0,
            'max_usage' => 1,
        ]);
    }

    public function test_used_code_cannot_be_reset_to_unused_via_update_code(): void
    {
        $code = $this->makeCode(GiftCardCode::STATUS_USED);
        $this->postJson($this->admin . '/gift-card/update-code', [
            'id' => $code->id, 'status' => GiftCardCode::STATUS_UNUSED,
        ])->assertBadRequest();
        $this->assertSame(GiftCardCode::STATUS_USED, (int) $code->fresh()->status);
    }

    public function test_other_status_bypasses_are_rejected_but_toggle_transition_is_allowed(): void
    {
        $unused = $this->makeCode(GiftCardCode::STATUS_UNUSED);
        $this->postJson($this->admin . '/gift-card/update-code', [
            'id' => $unused->id, 'status' => GiftCardCode::STATUS_DISABLED,
        ])->assertBadRequest();
        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $unused->fresh()->status);

        $used = $this->makeCode(GiftCardCode::STATUS_USED);
        $this->postJson($this->admin . '/gift-card/update-code', [
            'id' => $used->id, 'status' => GiftCardCode::STATUS_EXPIRED,
        ])->assertBadRequest();
        $this->assertSame(GiftCardCode::STATUS_USED, (int) $used->fresh()->status);

        // The one transition toggleCode allows: DISABLED -> UNUSED.
        $disabled = $this->makeCode(GiftCardCode::STATUS_DISABLED);
        $this->postJson($this->admin . '/gift-card/update-code', [
            'id' => $disabled->id, 'status' => GiftCardCode::STATUS_UNUSED,
        ])->assertOk();
        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $disabled->fresh()->status);

        // Same-status write stays a harmless no-op.
        $this->postJson($this->admin . '/gift-card/update-code', [
            'id' => $disabled->id, 'status' => GiftCardCode::STATUS_UNUSED,
            'expires_at' => 4102444800,
        ])->assertOk();
        $this->assertSame(4102444800, (int) $disabled->fresh()->expires_at);
    }

    public function test_update_code_expires_at_is_bounded(): void
    {
        $code = $this->makeCode(GiftCardCode::STATUS_UNUSED);
        $this->postJson($this->admin . '/gift-card/update-code', [
            'id' => $code->id, 'expires_at' => -5,
        ])->assertUnprocessable();
        $this->postJson($this->admin . '/gift-card/update-code', [
            'id' => $code->id, 'expires_at' => 4102444801,
        ])->assertUnprocessable();
        $this->postJson($this->admin . '/gift-card/update-code', [
            'id' => $code->id, 'expires_at' => null,
        ])->assertOk();
    }

    // ---------- F-P-06-07 / F-P-06-08: Knowledge null handling ----------

    public function test_knowledge_fetch_missing_id_returns_designed_error_not_500(): void
    {
        $this->getJson($this->admin . '/knowledge/fetch?id=999999')
            ->assertBadRequest()->assertJsonPath('message', '知识不存在');
    }

    public function test_knowledge_save_update_missing_id_returns_designed_error_not_500(): void
    {
        $this->postJson($this->admin . '/knowledge/save', [
            'id' => 999999, 'category' => 'faq', 'language' => 'zh-CN',
            'title' => 't', 'body' => 'b',
        ])->assertBadRequest()->assertJsonPath('message', '知识不存在');
    }

    public function test_knowledge_fetch_and_save_update_existing_still_work(): void
    {
        $knowledge = Knowledge::create([
            'category' => 'faq', 'language' => 'zh-CN', 'title' => 'old', 'body' => 'b', 'show' => 1,
        ]);
        $this->getJson($this->admin . '/knowledge/fetch?id=' . $knowledge->id)
            ->assertOk()->assertJsonPath('data.title', 'old');
        $this->postJson($this->admin . '/knowledge/save', [
            'id' => $knowledge->id, 'category' => 'faq', 'language' => 'zh-CN',
            'title' => 'new', 'body' => 'b2',
        ])->assertOk();
        $this->assertSame('new', $knowledge->fresh()->title);
    }

    // ---------- F-P-06-18: Log3 investigation audit coverage ----------

    private function log3Base(): string
    {
        DB::table('v2_settings')->updateOrInsert(
            ['name' => 'log3_investigation_admin_ids'],
            ['value' => (string) $this->adminUser->id],
        );
        return $this->admin . '/suzu/log3';
    }

    private function log3Headers(): array
    {
        return ['X-Log3-Reason' => 'r2p2045 audit coverage check'];
    }

    public function test_log3_mapping_and_investigation_endpoints_write_audit_rows(): void
    {
        $base = $this->log3Base();
        $headers = $this->log3Headers();

        $this->getJson($base . '/entry-mappings', $headers)->assertOk();
        $this->assertDatabaseHas('log3_access_audit', [
            'action' => 'view', 'target_type' => 'entry_mapping',
            'actor_id' => (string) $this->adminUser->id,
        ]);

        $created = $this->postJson($base . '/entry-mappings', [
            'mapping_version' => 'r2p2045-v1',
            'entry_kind' => 'relay_machine',
            'machine_id' => 1,
            'group_key' => 'A',
            'alias_set' => ['node_ids' => [101]],
            'effective_from' => '2026-12-01T09:00:00Z',
            'effective_to' => null,
        ], $headers)->assertCreated();
        $mappingId = (int) $created->json('data.id');
        $this->assertDatabaseHas('log3_access_audit', [
            'action' => 'create', 'target_type' => 'entry_mapping', 'target_id' => (string) $mappingId,
        ]);

        $window = '?window_start_utc=2026-12-02T00:00:00Z&window_end_utc=2026-12-03T00:00:00Z';
        $this->getJson($base . '/investigations/' . $mappingId . '/l1' . $window, $headers)->assertOk();
        $this->assertDatabaseHas('log3_access_audit', [
            'action' => 'view', 'target_type' => 'investigation-l1', 'target_id' => (string) $mappingId,
        ]);
        $this->getJson($base . '/investigations/' . $mappingId . '/l2' . $window, $headers)->assertOk();
        $this->assertDatabaseHas('log3_access_audit', [
            'action' => 'view', 'target_type' => 'investigation-l2', 'target_id' => (string) $mappingId,
        ]);

        $this->postJson($base . '/signals/correlate', [
            'mapping_id' => $mappingId,
            'window_start_utc' => '2026-12-02T00:00:00Z',
            'window_end_utc' => '2026-12-03T00:00:00Z',
        ], $headers)->assertOk();
        $this->assertDatabaseHas('log3_access_audit', [
            'action' => 'view', 'target_type' => 'signal-correlation', 'target_id' => (string) $mappingId,
        ]);

        $this->postJson($base . '/entry-mappings/' . $mappingId . '/retire', [], $headers)->assertOk();
        $this->assertDatabaseHas('log3_access_audit', [
            'action' => 'retire', 'target_type' => 'entry_mapping', 'target_id' => (string) $mappingId,
        ]);
    }

    // ---------- F-P-06-29: MachineFulfillment write-entry validation ----------

    private function machineUrl(string $suffix): string
    {
        return $this->admin . '/suzu/machine-fulfillment/999999/' . $suffix;
    }

    public function test_machine_backfill_ip_validates_format_before_service(): void
    {
        $this->postJson($this->machineUrl('backfill-ip'), [
            'confirm' => true, 'public_ip' => '999.1.1.1',
        ])->assertUnprocessable();
        $this->postJson($this->machineUrl('backfill-ip'), [
            'confirm' => true, 'public_ip' => '203.0.113.10', 'vendor_name' => ['not-a-string'],
        ])->assertUnprocessable();
        $this->postJson($this->machineUrl('backfill-ip'), [
            'confirm' => true, 'public_ip' => '203.0.113.10', 'resource_expires_at' => 'not-a-date',
        ])->assertUnprocessable();
        // A well-formed payload passes the new gate and reaches the
        // fulfilment lookup (404 for the unknown id).
        $this->postJson($this->machineUrl('backfill-ip'), [
            'confirm' => true, 'public_ip' => '203.0.113.10',
            'vendor_name' => 'vendor', 'resource_expires_at' => '2027-01-01 00:00:00',
        ])->assertNotFound();
    }

    public function test_machine_other_write_entries_validate_format(): void
    {
        $this->postJson($this->machineUrl('mark-blocked'), [
            'confirm' => true, 'note' => ['not-a-string'],
        ])->assertUnprocessable();
        $this->postJson($this->machineUrl('mark-blocked'), [
            'confirm' => true, 'note' => 'blocked note',
        ])->assertNotFound();

        $this->postJson($this->machineUrl('reclaim-step'), [
            'confirm' => true, 'step' => 'not_a_step',
        ])->assertUnprocessable();
        $this->postJson($this->machineUrl('reclaim-step'), [
            'confirm' => true, 'step' => 'entitlement_stopped', 'disposal_confirmed_at' => 'junk',
        ])->assertUnprocessable();
        $this->postJson($this->machineUrl('reclaim-step'), [
            'confirm' => true, 'step' => 'entitlement_stopped',
        ])->assertNotFound();

        $this->postJson($this->machineUrl('record-legacy-access-verification'), [
            'confirm' => true, 'checked_at' => '2026-12-01 10:00:00', 'method' => 'ssh',
            'access_evidence_ref' => 'ref-1', 'results' => 'not-an-array',
        ])->assertUnprocessable();
        $this->postJson($this->machineUrl('record-legacy-access-verification'), [
            'confirm' => true, 'checked_at' => '2026-12-01 10:00:00', 'method' => 'ssh',
            'access_evidence_ref' => 'ref-1', 'results' => [101 => ['nested']],
        ])->assertUnprocessable();
        $this->postJson($this->machineUrl('record-legacy-access-verification'), [
            'confirm' => true, 'checked_at' => '2026-12-01 10:00:00', 'method' => 'ssh',
            'access_evidence_ref' => 'ref-1', 'results' => [101 => 'denied'],
        ])->assertNotFound();

        $this->postJson($this->machineUrl('confirm-region-retirement'), [
            'confirm' => true, 'disposal_confirmed_at' => 'junk',
        ])->assertUnprocessable();
        $this->postJson($this->machineUrl('confirm-region-retirement'), [
            'confirm' => true, 'vendor_name' => 'vendor', 'disposal_confirmed_at' => '2026-12-01 10:00:00',
        ])->assertNotFound();
    }
}
