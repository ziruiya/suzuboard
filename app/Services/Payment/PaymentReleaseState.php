<?php

namespace App\Services\Payment;

enum PaymentReleaseState: string
{
    case OBSERVATION = 'OBSERVATION';
    case PREPARED = 'PREPARED';
    case ENFORCED = 'ENFORCED';
    case PAUSED_SAFE = 'PAUSED_SAFE';
}
