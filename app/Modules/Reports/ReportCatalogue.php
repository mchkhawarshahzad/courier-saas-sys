<?php

namespace App\Modules\Reports;

use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Reports\Reports\Ageing;
use App\Modules\Reports\Reports\Booking;
use App\Modules\Reports\Reports\BranchPerformance;
use App\Modules\Reports\Reports\Delayed;
use App\Modules\Reports\Reports\Delivery;
use App\Modules\Reports\Reports\DeliverySuccess;
use App\Modules\Reports\Reports\HubPerformance;
use App\Modules\Reports\Reports\LostDamaged;
use App\Modules\Reports\Reports\MerchantPerformance;
use App\Modules\Reports\Reports\Report;
use App\Modules\Reports\Reports\ReturnReport;
use App\Modules\Reports\Reports\RiderPerformance;
use App\Modules\Reports\Reports\RoutePerformance;
use App\Modules\Reports\Reports\ShipmentReport;
use App\Modules\Reports\Reports\Undelivered;

class ReportCatalogue
{
    /** @return array<string, Report> */
    public static function all(): array
    {
        $reports = [new Booking, new Delivery, new DeliverySuccess, new Undelivered, new Ageing, new Delayed, new ReturnReport, new LostDamaged, new BranchPerformance, new HubPerformance, new RiderPerformance, new RoutePerformance, new MerchantPerformance];

        return array_combine(array_map(fn (Report $r) => $r->key(), $reports), $reports);
    }

    /** @return array<string, Report> merchants get the reports about shipments and returns, over their own */
    public static function for(User $user): array
    {
        return array_filter(self::all(), fn (Report $r) => $user->type !== UserType::Merchant || $r instanceof ShipmentReport || $r instanceof ReturnReport || $r instanceof DeliverySuccess);
    }

    public static function find(string $key, User $user): ?Report
    {
        return self::for($user)[$key] ?? null;
    }

    public static function mayExport(User $user): bool
    {
        return $user->hasPermission($user->type === UserType::Merchant ? 'portal.reports' : 'reports.export');
    }
}
