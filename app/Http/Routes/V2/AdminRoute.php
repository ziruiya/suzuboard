<?php
namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Admin\ConfigController;
use App\Http\Controllers\V2\Admin\TotpController;
use App\Http\Controllers\V2\Admin\MailTemplateController;
use App\Http\Controllers\V2\Admin\PlanController;
use App\Http\Controllers\V2\Admin\Server\GroupController;
use App\Http\Controllers\V2\Admin\Server\RouteController;
use App\Http\Controllers\V2\Admin\Server\ManageController;
use App\Http\Controllers\V2\Admin\Server\MachineController;
use App\Http\Controllers\V2\Admin\OrderController;
use App\Http\Controllers\V2\Admin\UserController;
use App\Http\Controllers\V2\Admin\StatController;
use App\Http\Controllers\V2\Admin\NoticeController;
use App\Http\Controllers\V2\Admin\CouponController;
use App\Http\Controllers\V2\Admin\GiftCardController;
use App\Http\Controllers\V2\Admin\KnowledgeController;
use App\Http\Controllers\V2\Admin\PaymentController;
use App\Http\Controllers\V2\Admin\SystemController;
use App\Http\Controllers\V2\Admin\SuzuEndpointController;
use App\Http\Controllers\V2\Admin\DistributionStatusController;
use App\Http\Controllers\V2\Admin\EnterpriseInventoryController;
use App\Http\Controllers\V2\Admin\RelayController;
use App\Http\Controllers\V2\Admin\ThemeController;
use App\Http\Controllers\V2\Admin\TrafficResetController;
use Illuminate\Contracts\Routing\Registrar;

class AdminRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())),
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            $router->group(['prefix' => 'totp'], function ($router) {
                $router->get('/status', [TotpController::class, 'status']);
                $router->post('/setup', [TotpController::class, 'setup'])->name('totp.setup');
                $router->post('/enable', [TotpController::class, 'enable'])->name('totp.enable');
                $router->post('/disable', [TotpController::class, 'disable'])->name('totp.disable');
                $router->post('/recovery/regenerate', [TotpController::class, 'regenerate'])->name('totp.recovery_regenerate');
                $router->post('/reset/{userId}', [TotpController::class, 'reset'])->whereNumber('userId')->name('totp.reset_by_admin');
            });

            // Config
            $router->group([
                'prefix' => 'config'
            ], function ($router) {
                $router->get('/fetch', [ConfigController::class, 'fetch']);
                $router->post('/save', [ConfigController::class, 'save']);
                $router->get('/getEmailTemplate', [ConfigController::class, 'getEmailTemplate']);
                $router->get('/getThemeTemplate', [ConfigController::class, 'getThemeTemplate']);
                $router->post('/setTelegramWebhook', [ConfigController::class, 'setTelegramWebhook']);
                $router->post('/testSendMail', [ConfigController::class, 'testSendMail']);
            });

            // Mail Templates
            $router->group([
                'prefix' => 'mail/template'
            ], function ($router) {
                $router->get('/list', [MailTemplateController::class, 'list']);
                $router->get('/get', [MailTemplateController::class, 'get']);
                $router->post('/save', [MailTemplateController::class, 'save']);
                $router->post('/reset', [MailTemplateController::class, 'reset']);
                $router->post('/test', [MailTemplateController::class, 'test']);
            });

            // Plan
            $router->group([
                'prefix' => 'plan'
            ], function ($router) {
                $router->get('/fetch', [PlanController::class, 'fetch']);
                $router->post('/save', [PlanController::class, 'save']);
                $router->post('/drop', [PlanController::class, 'drop']);
                $router->post('/update', [PlanController::class, 'update']);
                $router->post('/sort', [PlanController::class, 'sort']);
            });

            // Server
            $router->group([
                'prefix' => 'server/group'
            ], function ($router) {
                $router->get('/fetch', [GroupController::class, 'fetch']);
                $router->post('/save', [GroupController::class, 'save']);
                $router->post('/drop', [GroupController::class, 'drop']);
            });
            $router->group([
                'prefix' => 'server/route'
            ], function ($router) {
                $router->get('/fetch', [RouteController::class, 'fetch']);
                $router->post('/save', [RouteController::class, 'save']);
                $router->post('/drop', [RouteController::class, 'drop']);
            });
            // 节点管理接口
            $router->group([
                'prefix' => 'server/manage'
            ], function ($router) {
                $router->get('/getNodes', [ManageController::class, 'getNodes']);
                $router->post('/update', [ManageController::class, 'update']);
                $router->post('/save', [ManageController::class, 'save']);
                $router->post('/drop', [ManageController::class, 'drop']);
                $router->post('/copy', [ManageController::class, 'copy']);
                $router->post('/sort', [ManageController::class, 'sort']);
                $router->post('/batchDelete', [ManageController::class, 'batchDelete']);
                $router->post('/batchUpdate', [ManageController::class, 'batchUpdate']);
                $router->post('/resetTraffic', [ManageController::class, 'resetTraffic']);
                $router->post('/batchResetTraffic', [ManageController::class, 'batchResetTraffic']);
                $router->get('/generateEchKey', [ManageController::class, 'generateEchKey']);
            });

            // 机器管理接口
            $router->group([
                'prefix' => 'server/machine'
            ], function ($router) {
                $router->get('/fetch', [MachineController::class, 'fetch']);
                $router->post('/save', [MachineController::class, 'save']);
                $router->post('/setRole', [MachineController::class, 'setRole'])->name('admin.machine.set-role');
                $router->post('/drop', [MachineController::class, 'drop']);
                $router->post('/resetToken', [MachineController::class, 'resetToken']);
                // F-P-06-33 convergence batch: the standing credential
                // reads (getToken / installCommand, POST-only since
                // F-P-11-46) are deleted. Disclosure goes through the
                // reveal channel only: revealToken /
                // revealInstallCommand grant a single-use 60-second
                // ticket (confirm=true, grant audit-logged) and
                // redeemReveal produces the plaintext exactly once —
                // all three behind the independent machine.reveal
                // permission gate (MachineRevealGate allowlist).
                $router->post('/revealToken', [MachineController::class, 'revealToken'])->middleware('machine.reveal');
                $router->post('/revealInstallCommand', [MachineController::class, 'revealInstallCommand'])->middleware('machine.reveal')->name('admin.machine.reveal-install-command');
                $router->post('/redeemReveal', [MachineController::class, 'redeemReveal'])->middleware('machine.reveal')->name('admin.machine.redeem-reveal');
                $router->get('/nodes', [MachineController::class, 'nodes']);
                $router->get('/history', [MachineController::class, 'history']);
            });

            // Order
            $router->group([
                'prefix' => 'order'
            ], function ($router) {
                $router->any('/fetch', [OrderController::class, 'fetch']);
                $router->post('/update', [OrderController::class, 'update']);
                $router->post('/assign', [OrderController::class, 'assign']);
                $router->post('/paid', [OrderController::class, 'paid']);
                $router->post('/cancel', [OrderController::class, 'cancel']);
                $router->post('/detail', [OrderController::class, 'detail']);
            });

            // Commission withdrawals (SB-MONEY-016)
            $router->group([
                'prefix' => 'commission-withdraw'
            ], function ($router) {
                $router->post('/settle', [\App\Http\Controllers\V2\Admin\CommissionWithdrawalController::class, 'settle']);
                $router->post('/reject', [\App\Http\Controllers\V2\Admin\CommissionWithdrawalController::class, 'reject']);
            });

            // User
            $router->group([
                'prefix' => 'user'
            ], function ($router) {
                $router->any('/fetch', [UserController::class, 'fetch']);
                $router->post('/update', [UserController::class, 'update']);
                $router->get('/getUserInfoById', [UserController::class, 'getUserInfoById']);
                $router->post('/generate', [UserController::class, 'generate']);
                $router->post('/dumpCSV', [UserController::class, 'dumpCSV']);
                $router->post('/sendMail', [UserController::class, 'sendMail']);
                $router->post('/ban', [UserController::class, 'ban']);
                $router->post('/resetSecret', [UserController::class, 'resetSecret']);
                $router->post('/setInviteUser', [UserController::class, 'setInviteUser']);
                $router->get('/govStatus', [UserController::class, 'govStatus']);
                $router->post('/govRelease', [UserController::class, 'govRelease']);
                $router->post('/destroy', [UserController::class, 'destroy']);
            });

            // Stat
            $router->group([
                'prefix' => 'stat'
            ], function ($router) {
                $router->get('/getOverride', [StatController::class, 'getOverride']);
                $router->get('/getStats', [StatController::class, 'getStats']);
                $router->get('/getServerLastRank', [StatController::class, 'getServerLastRank']);
                $router->get('/getServerYesterdayRank', [StatController::class, 'getServerYesterdayRank']);
                $router->get('/getOrder', [StatController::class, 'getOrder']);
                $router->any('/getStatUser', [StatController::class, 'getStatUser']);
                $router->get('/getRanking', [StatController::class, 'getRanking']);
                $router->get('/getStatRecord', [StatController::class, 'getStatRecord']);
                $router->get('/getTrafficRank', [StatController::class, 'getTrafficRank']);
            });

            // Notice
            $router->group([
                'prefix' => 'notice'
            ], function ($router) {
                $router->get('/fetch', [NoticeController::class, 'fetch']);
                $router->post('/save', [NoticeController::class, 'save']);
                $router->post('/update', [NoticeController::class, 'update']);
                $router->post('/drop', [NoticeController::class, 'drop']);
                $router->post('/show', [NoticeController::class, 'show']);
                $router->post('/sort', [NoticeController::class, 'sort']);
            });

            $router->group([
                'prefix' => 'coupon'
            ], function ($router) {
                $router->any('/fetch', [CouponController::class, 'fetch']);
                $router->post('/generate', [CouponController::class, 'generate']);
                $router->post('/drop', [CouponController::class, 'drop']);
                $router->post('/show', [CouponController::class, 'show']);
                $router->post('/update', [CouponController::class, 'update']);
            });

            // Gift Card
            $router->group([
                'prefix' => 'gift-card'
            ], function ($router) {
                // Template management
                $router->any('/templates', [GiftCardController::class, 'templates']);
                $router->post('/create-template', [GiftCardController::class, 'createTemplate']);
                $router->post('/update-template', [GiftCardController::class, 'updateTemplate']);
                $router->post('/delete-template', [GiftCardController::class, 'deleteTemplate']);

                // Code management
                $router->post('/generate-codes', [GiftCardController::class, 'generateCodes']);
                $router->any('/codes', [GiftCardController::class, 'codes']);
                $router->post('/toggle-code', [GiftCardController::class, 'toggleCode']);
                $router->get('/export-codes', [GiftCardController::class, 'exportCodes']);
                $router->post('/update-code', [GiftCardController::class, 'updateCode']);
                $router->post('/delete-code', [GiftCardController::class, 'deleteCode']);

                // Usage records
                $router->any('/usages', [GiftCardController::class, 'usages']);

                // Statistics
                $router->any('/statistics', [GiftCardController::class, 'statistics']);
                $router->get('/types', [GiftCardController::class, 'types']);
            });

            // Knowledge
            $router->group([
                'prefix' => 'knowledge'
            ], function ($router) {
                $router->get('/fetch', [KnowledgeController::class, 'fetch']);
                $router->get('/getCategory', [KnowledgeController::class, 'getCategory']);
                $router->post('/save', [KnowledgeController::class, 'save']);
                $router->post('/show', [KnowledgeController::class, 'show']);
                $router->post('/drop', [KnowledgeController::class, 'drop']);
                $router->post('/sort', [KnowledgeController::class, 'sort']);
            });

            // Payment  
            $router->group([
                'prefix' => 'payment'
            ], function ($router) {
                $router->get('/fetch', [PaymentController::class, 'fetch']);
                $router->get('/getPaymentMethods', [PaymentController::class, 'getPaymentMethods']);
                $router->post('/getPaymentForm', [PaymentController::class, 'getPaymentForm']);
                $router->post('/save', [PaymentController::class, 'save']);
                $router->post('/drop', [PaymentController::class, 'drop']);
                $router->post('/show', [PaymentController::class, 'show']);
                $router->post('/sort', [PaymentController::class, 'sort']);
            });

            // System
            $router->group([
                'prefix' => 'system'
            ], function ($router) {
                $router->get('/getSystemStatus', [SystemController::class, 'getSystemStatus']);
                $router->get('/getQueueStats', [SystemController::class, 'getQueueStats']);
                $router->get('/getQueueWorkload', [SystemController::class, 'getQueueWorkload']);
                $router->get('/getQueueMasters', '\\Laravel\\Horizon\\Http\\Controllers\\MasterSupervisorController@index');
                $router->get('/getHorizonFailedJobs', [SystemController::class, 'getHorizonFailedJobs']);
                $router->any('/getAuditLog', [SystemController::class, 'getAuditLog']);
            });

            // Suzu Endpoint Recovery (SB-Endpoint-01): contracts, preflight, DNS cutover
            $router->group([
                'prefix' => 'suzu/endpoint'
            ], function ($router) {
                $router->get('/contracts', [SuzuEndpointController::class, 'contracts']);
                $router->get('/contract', [SuzuEndpointController::class, 'contract']);
                $router->post('/snapshot', [SuzuEndpointController::class, 'snapshot']);
                $router->get('/binding', [SuzuEndpointController::class, 'binding']);
                $router->post('/preflight', [SuzuEndpointController::class, 'preflight']);
                $router->post('/cutover', [SuzuEndpointController::class, 'cutover']);
                $router->post('/rollback', [SuzuEndpointController::class, 'rollback']);
                $router->get('/changes', [SuzuEndpointController::class, 'changes']);
            });

            // Suzu Enterprise Inventory (SB-ENT-INV-01)
            $router->group([
                'prefix' => 'suzu/enterprise'
            ], function ($router) {
                $router->get('/purposes', [EnterpriseInventoryController::class, 'purposes'])->name('suzu.enterprise.purposes');
                $router->post('/purposes/blueprint', [EnterpriseInventoryController::class, 'updateBlueprint']);
                $router->get('/kits', [EnterpriseInventoryController::class, 'kits']);
                $router->get('/kit', [EnterpriseInventoryController::class, 'kit']);
                $router->get('/lines', [EnterpriseInventoryController::class, 'lines'])->name('suzu.enterprise.lines');
                $router->get('/lines/buyers', [EnterpriseInventoryController::class, 'lineBuyers']);
                $router->get('/lines/ids', [EnterpriseInventoryController::class, 'lineIds']);
                $router->post('/kits/build', [EnterpriseInventoryController::class, 'build']);
                $router->post('/kits/confirm-rules', [EnterpriseInventoryController::class, 'confirmRules']);
                $router->post('/kits/verify', [EnterpriseInventoryController::class, 'verify']);
                $router->post('/kits/rebuild', [EnterpriseInventoryController::class, 'rebuild']);
                $router->post('/kits/revoke', [EnterpriseInventoryController::class, 'revoke']);
                $router->post('/kits/register-legacy', [EnterpriseInventoryController::class, 'registerLegacy']);
                $router->get('/rules', [EnterpriseInventoryController::class, 'rules']);
                $router->post('/rules', [EnterpriseInventoryController::class, 'registerRule']);
                $router->get('/alerts', [EnterpriseInventoryController::class, 'alerts']);
                $router->post('/alerts/ack', [EnterpriseInventoryController::class, 'ackAlert']);
                $router->get('/intents', [EnterpriseInventoryController::class, 'intents']);
            });

            // Business plans batch 3: dedicated-VPS fulfilment queue
            // (「待处理订单」). Writes require confirm=true, like the other
            // suzu admin surfaces.
            $router->group([
                'prefix' => 'suzu/machine-fulfillment'
            ], function ($router) {
                $c = \App\Http\Controllers\V2\Admin\MachineFulfillmentController::class;
                $router->get('/queue', [$c, 'queue'])->name('suzu.machine-fulfillment.queue');
                $router->get('/{id}', [$c, 'show'])->where('id', '[0-9]+');
                $router->post('/{id}/start-purchase', [$c, 'startPurchase'])->where('id', '[0-9]+');
                $router->post('/{id}/mark-blocked', [$c, 'markBlocked'])->where('id', '[0-9]+');
                $router->post('/{id}/backfill-ip', [$c, 'backfillIp'])->where('id', '[0-9]+');
                $router->post('/{id}/retry-verify', [$c, 'retryVerify'])->where('id', '[0-9]+');
                $router->post('/{id}/suspend', [$c, 'suspend'])->where('id', '[0-9]+');
                $router->post('/{id}/resume', [$c, 'resume'])->where('id', '[0-9]+');
                $router->post('/{id}/reclaim-step', [$c, 'reclaimStep'])->where('id', '[0-9]+');
                $router->post('/{id}/record-legacy-access-verification', [$c, 'recordLegacyAccessVerification'])->where('id', '[0-9]+');
                $router->post('/{id}/confirm-region-retirement', [$c, 'confirmRegionRetirement'])->where('id', '[0-9]+');
            });

            // Shard B4: 组别管理 (shard list/detail, assignment,
            // lifecycle, exception queue, move initiation). All
            // writes funnel into the shard service layer; see
            // ShardController.
            $router->group([
                'prefix' => 'suzu/shard'
            ], function ($router) {
                $c = \App\Http\Controllers\V2\Admin\ShardController::class;
                $router->get('/list', [$c, 'list'])->name('suzu.shard.list');
                $router->post('/create', [$c, 'create'])->name('suzu.shard.create');
                $router->get('/exceptions', [$c, 'exceptions'])->name('suzu.shard.exceptions');
                $router->get('/exceptions/{id}', [$c, 'exceptionDetail'])->where('id', '[0-9]+');
                $router->post('/exceptions/{id}/repair', [$c, 'exceptionRepair'])->where('id', '[0-9]+');
                $router->post('/exceptions/{id}/resolve', [$c, 'exceptionResolve'])->where('id', '[0-9]+');
                $router->post('/exceptions/{id}/refund-close', [$c, 'exceptionRefundClose'])->where('id', '[0-9]+');
                $router->post('/servers/create-in-shard', [$c, 'createServer'])->name('suzu.shard.servers.create');
                $router->post('/servers/{serverId}/assign', [$c, 'assignServer'])->where('serverId', '[0-9]+');
                $router->post('/machines/{machineId}/assign', [$c, 'assignMachine'])->where('machineId', '[0-9]+');
                $router->post('/machines/{machineId}/carries', [$c, 'machineCarries'])->where('machineId', '[0-9]+');
                $router->get('/users/{userId}/attribution', [$c, 'userAttribution'])->where('userId', '[0-9]+');
                $router->post('/users/{userId}/move', [$c, 'userMove'])->where('userId', '[0-9]+');
                $router->post('/users/{userId}/repair', [$c, 'userRepair'])->where('userId', '[0-9]+');
                $router->post('/moves/{moveId}/withdraw', [$c, 'moveWithdraw'])->where('moveId', '[0-9]+');
                // Shard B5: switch flips + move executor endpoints.
                $router->get('/moves', [$c, 'movesList'])->name('suzu.shard.moves');
                $router->post('/switches', [$c, 'switches'])->name('suzu.shard.switches');
                $router->post('/moves/{moveId}/commit', [$c, 'moveCommit'])->where('moveId', '[0-9]+');
                $router->post('/moves/{moveId}/verify', [$c, 'moveVerify'])->where('moveId', '[0-9]+');
                $router->post('/moves/{moveId}/fail', [$c, 'moveFail'])->where('moveId', '[0-9]+');
                $router->get('/{id}', [$c, 'detail'])->where('id', '[0-9]+');
                $router->post('/{id}/update', [$c, 'update'])->where('id', '[0-9]+');
                $router->post('/{id}/capacity', [$c, 'capacity'])->where('id', '[0-9]+');
                $router->post('/{id}/status', [$c, 'status'])->where('id', '[0-9]+');
                $router->get('/{id}/preflight', [$c, 'preflight'])->where('id', '[0-9]+');
                $router->get('/{id}/audit', [$c, 'audit'])->where('id', '[0-9]+');
            });

            // Suzu Relay (SB-RELAY-01): native relay machines, rules, config outbox
            $router->group([
                'prefix' => 'suzu/relay'
            ], function ($router) {
                $router->get('/machines', [RelayController::class, 'machines'])->name('suzu.relay.machines');
                $router->post('/machines/toggle', [RelayController::class, 'toggleMachine']);
                $router->post('/machines/tier', [RelayController::class, 'setTier']);
                $router->get('/nodes', [RelayController::class, 'nodes']);
                $router->get('/rules', [RelayController::class, 'rules']);
                $router->post('/rules', [RelayController::class, 'createRule']);
                $router->post('/rules/update', [RelayController::class, 'updateRule']);
                $router->post('/rules/toggle', [RelayController::class, 'toggleRule']);
                $router->post('/rules/drop', [RelayController::class, 'dropRule']);
                $router->get('/outbox', [RelayController::class, 'outbox']);
                $router->post('/rollback', [RelayController::class, 'rollback']);
                $router->post('/republish', [RelayController::class, 'republish']);
                $router->get('/address-changes', [RelayController::class, 'addressChanges']);
                $router->post('/address-changes/resume', [RelayController::class, 'resumeAddressChange']);
                $router->get('/audit', [RelayController::class, 'audit']);
            });

            // SB-AUTOHEAL H0: health overview (READ ONLY - no mutating routes)
            $router->group([
                'prefix' => 'suzu/autoheal'
            ], function ($router) {
                $c = \App\Http\Controllers\V2\Admin\AutohealController::class;
                $router->get('/overview', [$c, 'overview'])->name('suzu.autoheal.overview');
            });

            // 线路健康 page activity layer (AUTOHEAL counters/evaluations/
            // shadow audit + LOG-0 probes) — READ ONLY, no mutating routes.
            $router->group([
                'prefix' => 'suzu/health'
            ], function ($router) {
                $c = \App\Http\Controllers\V2\Admin\SuzuHealthController::class;
                $router->get('/activity', [$c, 'activity'])->name('suzu.health.activity');
            });

            // FIX3: distribution status data for the shell page at
            // /{secure_path}/suzu-distribution — READ ONLY, no mutating routes.
            // The web page itself is a shell with no name data; this JSON
            // endpoint is guarded by the group ['admin', 'log'] middleware.
            $router->group([
                'prefix' => 'suzu/distribution'
            ], function ($router) {
                $router->get('/status', [DistributionStatusController::class, 'status'])->name('suzu.distribution.status');
            });

            // LOG-3A: entry mapping registry and read-only investigation views.
            $router->group([
                'prefix' => 'suzu/log3',
                'middleware' => ['log3.investigation']
            ], function ($router) {
                $c = \App\Http\Controllers\V2\Admin\Log3InvestigationController::class;
                $router->get('/entry-mappings', [$c, 'mappings'])->name('log3.entry-mappings');
                $router->post('/entry-mappings', [$c, 'storeMapping']);
                $router->post('/entry-mappings/{id}/retire', [$c, 'retireMapping'])->where('id', '[0-9]+');
                $router->post('/signals/correlate', [$c, 'correlate']);
                $router->get('/investigations/{mappingId}/l1', [$c, 'l1'])->where('mappingId', '[0-9]+');
                $router->get('/investigations/{mappingId}/l2', [$c, 'l2'])->where('mappingId', '[0-9]+');
                // LOG-3B evidence lifecycle (no UI).
                $router->post('/freeze', [$c, 'issueFreeze']);
                $router->get('/slices/{id}', [$c, 'viewSlice'])->where('id', '[0-9]+');
                $router->post('/slices/{id}/extend', [$c, 'extendSlice'])->where('id', '[0-9]+');
                $router->delete('/slices/{id}', [$c, 'deleteSlice'])->where('id', '[0-9]+');
                $router->post('/slices/{id}/delete', [$c, 'deleteSlice'])->where('id', '[0-9]+');

                // LOG-3C: workbench, adjudication, category-rule versions, and audit.
                $workbench = \App\Http\Controllers\V2\Admin\Log3WorkbenchController::class;
                $router->get('/investigations/{mappingId}/l1-workbench', [$workbench, 'l1'])->where('mappingId', '[0-9]+');
                $router->get('/investigations/{mappingId}/l2-workbench', [$workbench, 'l2'])->where('mappingId', '[0-9]+');
                $router->get('/investigations/events/{eventId}/l3', [$workbench, 'l3'])->where('eventId', '[0-9]+');
                $router->get('/freeze/status', [$workbench, 'freezeStatus']);
                $router->get('/cases', [$workbench, 'listCases']);
                $router->post('/cases/open', [$workbench, 'openCase']);
                $router->post('/cases/{id}/state', [$workbench, 'transitionCase'])->where('id', '[0-9]+');
                $router->post('/cases/{id}/adjudicate', [$workbench, 'adjudicate'])->where('id', '[0-9]+');
                $router->get('/rules', [$workbench, 'listRules']);
                $router->post('/rules', [$workbench, 'createRule']);
                $router->post('/rules/{id}/update', [$workbench, 'updateRule'])->where('id', '[0-9]+');
                $router->get('/audit', [$workbench, 'auditQuery']);
            });

            // Theme
            $router->group([
                'prefix' => 'theme'
            ], function ($router) {
                $router->get('/getThemes', [ThemeController::class, 'getThemes']);
                $router->post('/upload', [ThemeController::class, 'upload']);
                $router->post('/delete', [ThemeController::class, 'delete']);
                $router->post('/saveThemeConfig', [ThemeController::class, 'saveThemeConfig']);
                $router->post('/getThemeConfig', [ThemeController::class, 'getThemeConfig']);
            });

            // Plugin
            $router->group([
                'prefix' => 'plugin'
            ], function ($router) {
                $router->get('/types', [\App\Http\Controllers\V2\Admin\PluginController::class, 'types']);
                $router->get('/getPlugins', [\App\Http\Controllers\V2\Admin\PluginController::class, 'index']);
                $router->post('/upload', [\App\Http\Controllers\V2\Admin\PluginController::class, 'upload']);
                $router->post('/delete', [\App\Http\Controllers\V2\Admin\PluginController::class, 'delete']);
                $router->post('install', [\App\Http\Controllers\V2\Admin\PluginController::class, 'install']);
                $router->post('uninstall', [\App\Http\Controllers\V2\Admin\PluginController::class, 'uninstall']);
                $router->post('enable', [\App\Http\Controllers\V2\Admin\PluginController::class, 'enable']);
                $router->post('disable', [\App\Http\Controllers\V2\Admin\PluginController::class, 'disable']);
                $router->get('config', [\App\Http\Controllers\V2\Admin\PluginController::class, 'getConfig']);
                $router->post('config', [\App\Http\Controllers\V2\Admin\PluginController::class, 'updateConfig']);
                $router->post('upgrade', [\App\Http\Controllers\V2\Admin\PluginController::class, 'upgrade']);
            });

            // 流量重置管理
            $router->group([
                'prefix' => 'traffic-reset'
            ], function ($router) {
                $router->get('logs', [TrafficResetController::class, 'logs']);
                $router->get('stats', [TrafficResetController::class, 'stats']);
                $router->get('user/{userId}/history', [TrafficResetController::class, 'userHistory']);
                $router->post('reset-user', [TrafficResetController::class, 'resetUser']);
            });
        });

    }
}
