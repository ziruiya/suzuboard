<?php

use App\Services\Payment\VerifiedPaymentFact;

return [
    'E1' => ['entry' => '网关回调', 'location' => 'V1/Guest/PaymentController::notify', 'trust' => '验签和独立查单', 'action' => VerifiedPaymentFact::class],
    'E2' => ['entry' => '人工置付', 'location' => 'V2/Admin/OrderController::paid', 'trust' => '管理员授权', 'action' => '强制备注、单列对账'],
    'E3' => ['entry' => '余额结账', 'location' => 'V1/User/OrderController::checkout', 'trust' => '余额账本', 'action' => '无需查单'],
    'E4' => ['entry' => '异步发放', 'location' => 'Jobs/OrderHandleJob::handle', 'trust' => 'PROCESSING', 'action' => '不产生付款'],
    'E5' => ['entry' => '流量包', 'location' => 'OrderService::open', 'trust' => '订单管线', 'action' => '继承 E1/E3'],
    'E6' => ['entry' => '礼品卡', 'location' => 'V1/User/GiftCardController::redeem', 'trust' => '卡码熵与用量限制', 'action' => '独立模型'],
    'E7' => ['entry' => '直改权益', 'location' => 'V2/Admin/UserController::update', 'trust' => '管理员授权', 'action' => '既有审计'],
    'E8' => ['entry' => '企业和机器交付', 'location' => 'OrderService::open', 'trust' => '订单管线', 'action' => '继承订单核验'],
    'E9' => ['entry' => '主机直改', 'location' => '应用外', 'trust' => '主机身份', 'action' => 'G0'],
];
