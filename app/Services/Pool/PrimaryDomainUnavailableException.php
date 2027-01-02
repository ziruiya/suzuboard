<?php

namespace App\Services\Pool;

use DomainException;

/**
 * Raised when a PRIMARY label cannot be picked because every
 * candidate parent domain is on the caller-supplied PRIMARY
 * exclusion list (batch-2 grouping plan, section 2.3). Distinct from
 * a generic pool failure so callers (the bootstrap command) can skip
 * the affected cohort safely and say so, instead of aborting the
 * whole run or silently violating the constraint.
 */
final class PrimaryDomainUnavailableException extends DomainException
{
}
