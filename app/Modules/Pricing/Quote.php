<?php

namespace App\Modules\Pricing;

use App\Core\Money\Money;
use App\Modules\Pricing\Models\RateRule;

final readonly class Quote
{
    /** @param  list<array{kind: string, description: string, amount: Money}>  $charges */
    public function __construct(
        public string $actualWeight,
        public string $volumetricWeight,
        public string $chargeableWeight,
        public array $charges,
        public Money $total,
        public ?int $versionId = null,
        public ?int $promotionId = null,
        public ?string $exchangeRate = null,
        public ?RateRule $rule = null,
    ) {}
}
