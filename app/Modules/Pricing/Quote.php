<?php

namespace App\Modules\Pricing;

use App\Core\Money\Money;

final readonly class Quote
{
    /** @param  list<array{kind: string, description: string, amount: Money}>  $charges */
    public function __construct(
        public string $actualWeight,
        public string $volumetricWeight,
        public string $chargeableWeight,
        public array $charges,
        public Money $total,
    ) {}
}
