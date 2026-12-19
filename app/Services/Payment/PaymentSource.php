<?php

namespace App\Services\Payment;

enum PaymentSource: string
{
    case CALLBACK_QUERY = 'callback_query';
    case POLLING = 'polling';
    case COMPENSATION = 'compensation';
    case RECONCILIATION = 'reconciliation';
}
