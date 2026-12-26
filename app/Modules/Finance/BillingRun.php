<?php

namespace App\Modules\Finance;

use App\Modules\Finance\Models\MerchantCharge;
use App\Modules\Merchants\Models\Merchant;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** Weekly and monthly invoices, for the last period that is over. Every period is invoiced once per merchant and currency. */
class BillingRun
{
    public function __construct(private readonly Invoicing $invoicing, private readonly TenantContext $context) {}

    /** @return int invoices made */
    public function run(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::now($this->context->tenantOrFail()->timezone);
        $made = 0;

        foreach (['weekly' => [$today->startOfWeek()->subWeek(), $today->startOfWeek()->subDay()], 'monthly' => [$today->startOfMonth()->subMonthNoOverflow(), $today->startOfMonth()->subDay()]] as $cycle => [$from, $to]) {
            $open = MerchantCharge::query()->open()->where('charged_on', '<=', $to->toDateString())->whereIn('merchant_id', Merchant::query()->where('billing_cycle', $cycle)->select('id'))
                ->select('merchant_id', 'currency')->distinct()->orderBy('merchant_id')->orderBy('currency')->toBase()->get();

            foreach ($open as $row) {
                $key = $cycle === 'weekly' ? $from->isoFormat('GGGG-[W]WW') : $from->format('Y-m');
                $invoice = $this->invoicing->issue(Merchant::query()->findOrFail($row->merchant_id), $row->currency, null, ['from' => $from->toDateString(), 'until' => $to->toDateString(), 'period_key' => $key]);
                $made += (int) ($invoice->wasRecentlyCreated ?? false);
            }
        }

        return $made;
    }
}
