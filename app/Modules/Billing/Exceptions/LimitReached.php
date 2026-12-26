<?php

namespace App\Modules\Billing\Exceptions;

use App\Core\Exceptions\DomainRuleViolation;

class LimitReached extends DomainRuleViolation {}
