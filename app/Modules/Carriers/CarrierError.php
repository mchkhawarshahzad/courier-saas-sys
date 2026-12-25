<?php

namespace App\Modules\Carriers;

use App\Core\Exceptions\DomainRuleViolation;

class CarrierError extends DomainRuleViolation
{
    /** @param  bool  $again  whether the same call may work later */
    public function __construct(string $message, public readonly bool $again = false)
    {
        parent::__construct($message);
    }
}
