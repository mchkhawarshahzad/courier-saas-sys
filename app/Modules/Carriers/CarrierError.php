<?php

namespace App\Modules\Carriers;

use App\Core\Exceptions\DomainRuleViolation;

class CarrierError extends DomainRuleViolation
{
    /**
     * @param  bool  $again  whether the same call may work later
     * @param  int|null  $status  of the answer, if there was one
     */
    public function __construct(string $message, public readonly bool $again = false, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
