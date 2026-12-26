<?php

namespace App\Modules\Carriers\Adapters;

use App\Modules\Carriers\CarrierAdapter;
use App\Modules\Carriers\Models\CarrierAccount;

/** A local company without a program to talk to. Number, price and progress are typed in, and shown as typed in. */
class Manual extends CarrierAdapter
{
    public const CASH = true;

    public const LABEL = 'Local company, by hand';

    public function check(CarrierAccount $account): string
    {
        return $account->name;
    }
}
