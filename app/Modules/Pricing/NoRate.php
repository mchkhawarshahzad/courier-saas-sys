<?php

namespace App\Modules\Pricing;

use App\Core\Exceptions\DomainRuleViolation;

/** No price is set for this parcel. */
class NoRate extends DomainRuleViolation {}
