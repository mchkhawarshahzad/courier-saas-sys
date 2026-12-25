<?php

namespace App\Modules\Reports;

use App\Modules\Reports\Reports\Ageing;
use App\Modules\Reports\Reports\Booking;
use App\Modules\Reports\Reports\BranchPerformance;
use App\Modules\Reports\Reports\Delayed;
use App\Modules\Reports\Reports\Delivery;
use App\Modules\Reports\Reports\LostDamaged;
use App\Modules\Reports\Reports\Report;
use App\Modules\Reports\Reports\Undelivered;

class ReportCatalogue
{
    /** @return array<string, Report> */
    public static function all(): array
    {
        $reports = [new Booking, new Delivery, new Undelivered, new Ageing, new Delayed, new LostDamaged, new BranchPerformance];

        return array_combine(array_map(fn (Report $r) => $r->key(), $reports), $reports);
    }

    public static function find(string $key): ?Report
    {
        return self::all()[$key] ?? null;
    }
}
