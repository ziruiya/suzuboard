<?php

namespace App\Services\Cert;

use RuntimeException;

/** Any failure in the panel-central ACME / DNS-01 issuance path. */
final class AcmeException extends RuntimeException
{
}
