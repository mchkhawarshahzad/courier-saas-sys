<?php

namespace App\Modules\Billing\Enums;

use Illuminate\Support\Carbon;

enum BillingInterval: string
{
    case Monthly = 'monthly';
    case Annual = 'annual';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function per(): string
    {
        return $this === self::Monthly ? 'month' : 'year';
    }

    /** End of the period that starts at $from. Jan 31 + 1 month is the last day of February. */
    public function advance(Carbon $from): Carbon
    {
        return $this === self::Monthly ? $from->copy()->addMonthNoOverflow() : $from->copy()->addYearNoOverflow();
    }
}
