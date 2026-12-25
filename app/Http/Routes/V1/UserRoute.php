<?php
namespace App\Http\Routes\V1;

use App\Http\Controllers\V1\User\CommController;
use App\Http\Controllers\V1\User\CouponController;
use App\Http\Controllers\V1\User\GiftCardController;
use App\Http\Controllers\V1\User\InviteController;
use App\Http\Controllers\V1\User\KnowledgeController;
use App\Http\Controllers\V1\User\NoticeController;
use App\Http\Controllers\V1\User\OrderController;
use App\Http\Controllers\V1\User\EnterpriseLineController;
use App\Http\Controllers\V1\User\PlanController;
use App\Http\Controllers\V1\User\PoolDistributionController;
use App\Http\Controllers\V1\User\ServerController;
use App\Http\Controllers\V1\User\SsoController;
use App\Http\Controllers\V1\User\StatController;
use App\Http\Controllers\V1\User\TelegramController;
use App\Http\Controllers\V1\User\TicketController;
use App\Http\Controllers\V1\User\WithdrawController;
use App\Http\Controllers\V1\User\TrafficTopupController;
use App\Http\Controllers\V1\User\UserController;
use Illuminate\Contracts\Routing\Registrar;

class UserRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'user',
            'middleware' => 'user'
        ], function ($router) {
            // User
            // R2-P3-056 (F-P-12-07): resetSecurity is a state-changing
            // operation (rotates the subscription token) and no longer
            // accepts GET, which prefetchers/crawlers/cross-site embeds
            // could trigger. The current frontend POSTs with the account
            // password (which the controller re-verifies); a bare GET
            // could never succeed anyway because the password check
            // requires a body parameter.
            $router->post('/resetSecurity', [UserController::class, 'resetSecurity']);
            $router->post('/revokePrevToken', [UserController::class, 'revokePrevToken']);
            $router->get('/info', [UserController::class, 'info']);
            // TRAFFIC-TOPUP-20261208: registered in the V1 map — the
            // RouteServiceProvider serves /api/v1 from V1 route files
            // (the SPEC's V2 attribution was a probe error; see the
            // batch construction log). The V2 map carries the same two
            // routes under /api/v2, mirroring /info's dual presence.
            $router->get('/trafficTopup', [TrafficTopupController::class, 'status']);
            $router->post('/trafficTopup/claim', [TrafficTopupController::class, 'claim']);
            // TOPUP-PAID-20261212: create a paid topup order (payment
            // itself runs through the ordinary order checkout).
            $router->post('/trafficTopup/purchase', [TrafficTopupController::class, 'purchase']);
            $router->post('/changePassword', [UserController::class, 'changePassword']);
            $router->post('/update', [UserController::class, 'update']);
            $router->get('/getSubscribe', [UserController::class, 'getSubscribe']);
            // GLOBAL-ENTRY-20261221: same-origin relay that exchanges
            // the caller's own credential for a one-time global-site
            // ticket (browser-api has no CORS headers, so the SPA
            // cannot call it directly). target_origin is a server-side
            // constant inside the controller - never client input.
            $router->post('/sso/globalTicket', [SsoController::class, 'globalTicket'])->middleware('throttle:10,1');
            // S6: APK remote name list - only the caller's own cohort labels (PoolIssuanceGuard), no full-pool fallback.
            $router->get('/pool/names', [PoolDistributionController::class, 'names']);
            $router->get('/getStat', [UserController::class, 'getStat']);
            $router->get('/checkLogin', [UserController::class, 'checkLogin']);
            $router->post('/transfer', [UserController::class, 'transfer']);
            $router->post('/getQuickLoginUrl', [UserController::class, 'getQuickLoginUrl']);
            $router->get('/getActiveSession', [UserController::class, 'getActiveSession']);
            $router->post('/removeActiveSession', [UserController::class, 'removeActiveSession']);
            // Order
            $router->post('/order/save', [OrderController::class, 'save']);
            $router->post('/order/checkout', [OrderController::class, 'checkout']);
            $router->get('/order/check', [OrderController::class, 'check']);
            $router->get('/order/detail', [OrderController::class, 'detail']);
            $router->get('/order/fetch', [OrderController::class, 'fetch']);
            $router->get('/order/getPaymentMethod', [OrderController::class, 'getPaymentMethod']);
            $router->post('/order/cancel', [OrderController::class, 'cancel']);
            // Plan
            $router->get('/plan/fetch', [PlanController::class, 'fetch']);
            // Enterprise dedicated lines (SB-ENT-INV-01)
            $router->get('/enterprise/lines', [EnterpriseLineController::class, 'lines']);
            $router->get('/enterprise/catalog', [EnterpriseLineController::class, 'catalog']);
            // Business plans batch 3: two-tier member-center surface —
            // machine region catalog, business status, 「更换端口」 and the
            // SLA-overdue choice for dedicated-VPS fulfilments.
            $router->get('/business/machine-regions', [\App\Http\Controllers\V1\User\BusinessController::class, 'machineRegions']);
            $router->get('/business/status', [\App\Http\Controllers\V1\User\BusinessController::class, 'status']);
            $router->post('/business/rotate-port', [\App\Http\Controllers\V1\User\BusinessController::class, 'rotatePort']);
            $router->post('/business/choice', [\App\Http\Controllers\V1\User\BusinessController::class, 'choice']);
            // Invite
            $router->get('/invite/save', [InviteController::class, 'save']);
            $router->post('/invite/save', [InviteController::class, 'save']);
            $router->get('/invite/fetch', [InviteController::class, 'fetch']);
            $router->get('/invite/details', [InviteController::class, 'details']);
            // Notice
            $router->get('/notice/fetch', [NoticeController::class, 'fetch']);
            // Online consultation (floating support widget transport;
            // paths unchanged, the widget hardcodes them)
            $router->post('/ticket/reply', [TicketController::class, 'reply']);
            $router->post('/ticket/save', [TicketController::class, 'save']);
            $router->get('/ticket/fetch', [TicketController::class, 'fetch']);
            // Commission withdrawal (migrated off the ticket system in
            // v1.4.57; path unchanged, the compiled SPA calls it as-is)
            $router->post('/ticket/withdraw', [WithdrawController::class, 'withdraw']);
            // Server
            $router->get('/server/fetch', [ServerController::class, 'fetch']);
            // Coupon
            $router->post('/coupon/check', [CouponController::class, 'check']);
            // Gift Card
            $router->post('/gift-card/check', [GiftCardController::class, 'check']);
            $router->post('/gift-card/redeem', [GiftCardController::class, 'redeem']);
            $router->get('/gift-card/history', [GiftCardController::class, 'history']);
            $router->get('/gift-card/detail', [GiftCardController::class, 'detail']);
            $router->get('/gift-card/types', [GiftCardController::class, 'types']);
            // Telegram
            $router->get('/telegram/getBotInfo', [TelegramController::class, 'getBotInfo']);
            $router->post('/telegram/unbind', [TelegramController::class, 'unbind']);
            $router->get('/telegram/bind/pending', [TelegramController::class, 'bindPending']);
            $router->post('/telegram/bind/approve', [TelegramController::class, 'bindApprove']);
            $router->post('/telegram/bind/reject', [TelegramController::class, 'bindReject']);
            // Comm
            $router->get('/comm/config', [CommController::class, 'config']);
            $router->Post('/comm/getStripePublicKey', [CommController::class, 'getStripePublicKey']);
            // Knowledge
            $router->get('/knowledge/fetch', [KnowledgeController::class, 'fetch']);
            $router->get('/knowledge/getCategory', [KnowledgeController::class, 'getCategory']);
            // Stat
            $router->get('/stat/getTrafficLog', [StatController::class, 'getTrafficLog']);
        });
    }
}
