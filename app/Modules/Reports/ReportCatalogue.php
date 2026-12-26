<?php

namespace App\Modules\Reports;

use App\Modules\Billing\Entitlements;
use App\Modules\Branches\BranchAccess;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Reports\Reports\Ageing;
use App\Modules\Reports\Reports\Booking;
use App\Modules\Reports\Reports\BranchPerformance;
use App\Modules\Reports\Reports\Delayed;
use App\Modules\Reports\Reports\Delivery;
use App\Modules\Reports\Reports\DeliverySuccess;
use App\Modules\Reports\Reports\FranchisePerformance;
use App\Modules\Reports\Reports\HubPerformance;
use App\Modules\Reports\Reports\LostDamaged;
use App\Modules\Reports\Reports\MerchantPerformance;
use App\Modules\Reports\Reports\Money\BranchCash;
use App\Modules\Reports\Reports\Money\CashBook;
use App\Modules\Reports\Reports\Money\CodCollection;
use App\Modules\Reports\Reports\Money\CodOutstanding;
use App\Modules\Reports\Reports\Money\CodSettlements;
use App\Modules\Reports\Reports\Money\Expenses;
use App\Modules\Reports\Reports\Money\FinancialAudit;
use App\Modules\Reports\Reports\Money\Invoices;
use App\Modules\Reports\Reports\Money\Outstanding;
use App\Modules\Reports\Reports\Money\ProfitAndLoss;
use App\Modules\Reports\Reports\Money\RevenueByBranch;
use App\Modules\Reports\Reports\Money\RevenueByService;
use App\Modules\Reports\Reports\Money\RiderCash;
use App\Modules\Reports\Reports\Money\Tax;
use App\Modules\Reports\Reports\Money\TrialBalance;
use App\Modules\Reports\Reports\Report;
use App\Modules\Reports\Reports\ReturnReport;
use App\Modules\Reports\Reports\RiderPerformance;
use App\Modules\Reports\Reports\RoutePerformance;
use App\Modules\Reports\Reports\ShipmentReport;
use App\Modules\Reports\Reports\SlaCompliance;
use App\Modules\Reports\Reports\Undelivered;
use App\Tenancy\TenantContext;

class ReportCatalogue
{
    /** @return array<string, Report> */
    public static function all(): array
    {
        $reports = [new Booking, new Delivery, new DeliverySuccess, new SlaCompliance, new Undelivered, new Ageing, new Delayed, new ReturnReport, new LostDamaged, new BranchPerformance, new HubPerformance, new FranchisePerformance, new RiderPerformance, new RoutePerformance, new MerchantPerformance,
            new CodCollection, new CodOutstanding, new CodSettlements, new RiderCash, new BranchCash, new CashBook, new RevenueByBranch, new RevenueByService, new Expenses, new ProfitAndLoss, new Invoices, new Tax, new Outstanding, new TrialBalance, new FinancialAudit];

        return array_combine(array_map(fn (Report $r) => $r->key(), $reports), $reports);
    }

    /** @return array<string, Report> merchants get the reports about shipments and returns, over their own */
    public static function for(User $user): array
    {
        if ($user->type === UserType::Merchant) {
            return array_filter(self::all(), fn (Report $r) => $r instanceof ShipmentReport || $r instanceof ReturnReport || $r instanceof DeliverySuccess);
        }

        $everywhere = app(BranchAccess::class)->ids($user) === null;
        $advanced = app(Entitlements::class)->allows(app(TenantContext::class)->tenantOrFail(), 'advanced_reports');

        return array_filter(self::all(), fn (Report $r) => ($r->permission() === null || $user->hasPermission($r->permission())) && ($everywhere || ! $r->companyWide()) && ($advanced || ! $r->advanced()));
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
