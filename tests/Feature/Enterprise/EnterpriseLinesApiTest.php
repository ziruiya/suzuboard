<?php

namespace Tests\Feature\Enterprise;

use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryNode;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

/**
 * NODE-SPLIT (2026-11-29): admin enterprise-lines endpoints — the
 * line-level view behind the enterprise page's buyer filter and the
 * node-manage tab injection. Classification truth = the inventory
 * node registry; buyer truth = kit.current_user_id.
 */
class EnterpriseLinesApiTest extends EnterpriseTestCase
{
    private User $admin;
    private User $buyer;
    private EnterpriseInventoryKit $kitA;
    private EnterpriseInventoryKit $kitB;
    private Server $ordinaryServer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser(['is_admin' => 1, 'email' => 'admin@example.com']);
        $this->buyer = $this->makeUser(['email' => 'buyer@example.com']);
        $this->kitA = $this->buildReadyKit();
        $this->kitB = $this->buildReadyKit();
        // An ordinary (non-enterprise) node that must never leak into
        // the enterprise line views.
        $this->ordinaryServer = $this->makePlainServer([$this->ordinaryGroup->id], [
            'name' => '普通节点-测试',
            'sort' => 101,
        ]);
    }

    private function uriBySuffix(string $suffix): string
    {
        foreach (Route::getRoutes() as $route) {
            if (str_ends_with($route->uri(), $suffix)) {
                return '/' . $route->uri();
            }
        }
        $this->fail("route *{$suffix} is not registered");
    }

    private function assignKit(EnterpriseInventoryKit $kit, User $user, int $orderId): void
    {
        EnterpriseInventoryKit::withoutStatusGuard(function () use ($kit, $user, $orderId) {
            $kit->forceFill([
                'status' => EnterpriseInventoryKit::STATUS_ASSIGNED,
                'current_user_id' => $user->id,
                'current_order_id' => $orderId,
                'assigned_at' => now(),
            ])->save();
        });
    }

    public function test_routes_are_registered(): void
    {
        $uris = collect(Route::getRoutes())->map(fn($r) => $r->uri());
        foreach (['suzu/enterprise/lines', 'suzu/enterprise/lines/buyers', 'suzu/enterprise/lines/ids'] as $suffix) {
            $this->assertTrue(
                $uris->contains(fn($uri) => str_ends_with($uri, $suffix)),
                "route {$suffix} is not registered"
            );
        }
    }

    public function test_lines_lists_every_inventory_node_and_nothing_else(): void
    {
        Sanctum::actingAs($this->admin);
        $response = $this->getJson($this->uriBySuffix('suzu/enterprise/lines'));
        $response->assertOk();
        $data = $response->json('data');
        $this->assertSame(4, $data['counts']['total']);
        $this->assertSame(0, $data['counts']['assigned']);
        $this->assertSame(4, $data['counts']['unassigned']);
        $this->assertSame(4, $data['counts']['filtered']);
        $serverIds = collect($data['lines'])->pluck('server_id')->all();
        $this->assertEqualsCanonicalizing(
            EnterpriseInventoryNode::pluck('server_id')->map(fn($i) => (int) $i)->all(),
            $serverIds
        );
        $this->assertNotContains($this->ordinaryServer->id, $serverIds);
        foreach ($data['lines'] as $line) {
            $this->assertNull($line['buyer']);
            $this->assertContains($line['role'], ['primary', 'backup']);
            $this->assertContains($line['kit_id'], [$this->kitA->id, $this->kitB->id]);
        }
    }

    public function test_lines_buyer_filter_and_unassigned_filter(): void
    {
        $this->assignKit($this->kitA, $this->buyer, 424242);
        Sanctum::actingAs($this->admin);

        $byBuyer = $this->getJson($this->uriBySuffix('suzu/enterprise/lines') . '?buyer=' . $this->buyer->id);
        $byBuyer->assertOk();
        $data = $byBuyer->json('data');
        $this->assertSame(2, $data['counts']['filtered']);
        $this->assertSame(4, $data['counts']['total'], 'counts stay global under a filter');
        $this->assertSame(2, $data['counts']['assigned']);
        $this->assertSame(2, $data['counts']['unassigned']);
        foreach ($data['lines'] as $line) {
            $this->assertSame($this->kitA->id, $line['kit_id']);
            $this->assertSame($this->buyer->id, $line['buyer']['id']);
            $this->assertSame('buyer@example.com', $line['buyer']['email']);
            $this->assertSame(424242, $line['order_id']);
        }

        $unassigned = $this->getJson($this->uriBySuffix('suzu/enterprise/lines') . '?buyer=unassigned');
        $unassigned->assertOk();
        $uData = $unassigned->json('data');
        $this->assertSame(2, $uData['counts']['filtered']);
        foreach ($uData['lines'] as $line) {
            $this->assertSame($this->kitB->id, $line['kit_id']);
            $this->assertNull($line['buyer']);
        }
    }

    public function test_line_buyers_aggregates_match_lines_truth(): void
    {
        $this->assignKit($this->kitA, $this->buyer, 424242);
        Sanctum::actingAs($this->admin);
        $response = $this->getJson($this->uriBySuffix('suzu/enterprise/lines/buyers'));
        $response->assertOk();
        $data = $response->json('data');
        $this->assertSame(4, $data['total_lines']);
        $this->assertSame(2, $data['unassigned_lines']);
        $this->assertCount(1, $data['buyers']);
        $this->assertSame($this->buyer->id, $data['buyers'][0]['user_id']);
        $this->assertSame('buyer@example.com', $data['buyers'][0]['email']);
        $this->assertSame(1, $data['buyers'][0]['kits']);
        $this->assertSame(2, $data['buyers'][0]['lines']);
    }

    public function test_line_ids_reconcile_with_the_server_table(): void
    {
        Sanctum::actingAs($this->admin);
        $response = $this->getJson($this->uriBySuffix('suzu/enterprise/lines/ids'));
        $response->assertOk();
        $data = $response->json('data');
        $this->assertEqualsCanonicalizing(
            EnterpriseInventoryNode::pluck('server_id')->map(fn($i) => (int) $i)->all(),
            $data['enterprise_server_ids']
        );
        $this->assertSame(Server::count(), $data['counts']['total']);
        $this->assertSame(4, $data['counts']['enterprise']);
        $this->assertSame(Server::count() - 4, $data['counts']['ordinary']);
        $this->assertNotContains($this->ordinaryServer->id, $data['enterprise_server_ids']);
    }

    public function test_line_ids_fail_loudly_on_orphan_registry_row(): void
    {
        // GPT M-05: a registry row pointing at a deleted server must
        // fail the classification endpoint, never silently skew the
        // ordinary count; lines() excludes the dead row everywhere.
        $node = $this->kitA->nodes()->first();
        \Illuminate\Support\Facades\DB::table('v2_server')->where('id', $node->server_id)->delete();
        Sanctum::actingAs($this->admin);
        $response = $this->getJson($this->uriBySuffix('suzu/enterprise/lines/ids'));
        $response->assertStatus(500);
        $this->assertSame('fail', $response->json('status'));

        $lines = $this->getJson($this->uriBySuffix('suzu/enterprise/lines'));
        $lines->assertOk();
        $this->assertSame(3, $lines->json('data.counts.total'));
        $this->assertSame(3, $lines->json('data.counts.filtered'));
        $buyers = $this->getJson($this->uriBySuffix('suzu/enterprise/lines/buyers'));
        $buyers->assertOk();
        $this->assertSame(3, $buyers->json('data.total_lines'));
    }

    public function test_line_ids_fail_loudly_on_duplicate_binding(): void
    {
        // GPT M-05: the same server bound by two kits corrupts every
        // derived count; the endpoint must refuse to classify.
        $kitC = $this->buildReadyKit();
        $victim = $kitC->nodes()->where('node_role', 'primary')->first();
        $dupeOf = $this->kitA->nodes()->where('node_role', 'primary')->first();
        $victim->forceFill(['server_id' => $dupeOf->server_id])->save();
        Sanctum::actingAs($this->admin);
        $response = $this->getJson($this->uriBySuffix('suzu/enterprise/lines/ids'));
        $response->assertStatus(500);
        $this->assertSame('fail', $response->json('status'));

        // F-TP-04-03: the same duplicate binding through the lines and
        // lines/buyers endpoints. Measured behaviour (pinned): both stay
        // available and count per inventory NODE — 6 nodes across the
        // three kits — so the shared server surfaces as two lines with
        // the same server_id. Only the ids classification endpoint
        // refuses (500 above); the divergence is pinned, not hidden.
        $lines = $this->getJson($this->uriBySuffix('suzu/enterprise/lines'));
        $lines->assertOk();
        $this->assertSame(6, $lines->json('data.counts.total'));
        $this->assertSame(6, $lines->json('data.counts.filtered'));
        $serverIds = collect($lines->json('data.lines'))->pluck('server_id')->all();
        $this->assertSame(6, count($serverIds));
        $this->assertSame(2, count(array_filter($serverIds, fn ($id) => (int) $id === (int) $dupeOf->server_id)));

        $buyers = $this->getJson($this->uriBySuffix('suzu/enterprise/lines/buyers'));
        $buyers->assertOk();
        $this->assertSame(6, $buyers->json('data.total_lines'));
        $this->assertSame(6, $buyers->json('data.unassigned_lines'));
    }

    public function test_lines_endpoints_reject_non_admin(): void
    {
        Sanctum::actingAs($this->buyer);
        $this->getJson($this->uriBySuffix('suzu/enterprise/lines'))->assertForbidden();
        $this->getJson($this->uriBySuffix('suzu/enterprise/lines/buyers'))->assertForbidden();
        $this->getJson($this->uriBySuffix('suzu/enterprise/lines/ids'))->assertForbidden();
    }

    public function test_lines_endpoints_reject_guests(): void
    {
        // F-TP-04-02: no Sanctum actingAs at all — the authentication
        // layer itself must refuse (measured: the admin middleware
        // answers 403, not 401), and nothing about buyers or orders
        // may leak in the body.
        foreach (['suzu/enterprise/lines', 'suzu/enterprise/lines/buyers', 'suzu/enterprise/lines/ids'] as $suffix) {
            $response = $this->getJson($this->uriBySuffix($suffix));
            $response->assertForbidden();
            $this->assertStringNotContainsString('buyer@example.com', $response->getContent());
        }
    }
}
