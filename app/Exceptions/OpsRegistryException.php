<?php

namespace App\Exceptions;

use Exception;

/**
 * BRC Phase 1: raised when the operations registry has no valid
 * configuration to serve, or a caller violates the registry rules
 * (non-whitelist override, unknown secret reference, immutable
 * snapshot conflict). Always fail-loud, never silently ignored.
 */
class OpsRegistryException extends Exception
{
}
