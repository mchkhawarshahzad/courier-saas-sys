<?php

namespace App\Modules\Finance;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Pricing\PriceBook;
use App\Modules\Pricing\Quoter;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** How much a merchant owes, and whether more is allowed. */
class Credit
{
    public function __construct(private readonly TenantContext $context, private readonly Accounts $accounts) {}

    /**
     * Open invoices, charges not invoiced yet and shipments booked but not accepted, less money received in advance.
     * Amounts in several currencies are added up in the merchant's own at today's rate.
     *
     * @return array{owed: Money, uninvoiced: Money, booked: Money, credit: Money, used: Money, limit: Money|null}
     */
    public function position(Merchant $merchant): array
    {
        $currency = $merchant->currency ?? $this->context->tenantOrFail()->currency;
        $book = null;
        $sum = function (iterable $amounts) use ($currency, &$book) {
            $total = Money::zero($currency);

            foreach ($amounts as $of => $amount) {
                $total = $total->plus($of === $currency ? Money::of((string) $amount, $currency)
                    : Quoter::round(($book ??= new PriceBook($this->context))->factor($of, $currency)->multipliedBy((string) $amount), $currency));
            }

            return $total;
        };
        $balance = fn (string $purpose, int $sign) => $sum(DB::table('ledger_balances')->where('tenant_id', $merchant->tenant_id)->where('ledger_account_id', $this->accounts->get($purpose)->id)
            ->where('party_type', 'merchant')->where('party_id', $merchant->id)->selectRaw('currency, amount * ? as amount', [$sign])->pluck('amount', 'currency'));
        $booked = $sum(Shipment::query()->where('merchant_id', $merchant->id)->where('payment_method', 'account')->where('is_reserved', false)->whereIn('category', ['booked', 'pickup', 'held'])
            ->whereNotExists(fn ($q) => $q->from('merchant_charges')->whereColumn('live_shipment', 'shipments.id')->where('kind', 'shipping'))->groupBy('currency')->selectRaw('currency, SUM(total_amount) as amount')->pluck('amount', 'currency'));
        [$owed, $uninvoiced, $credit] = [$balance('receivables', 1), $balance('uninvoiced', 1), $balance('merchant_credit', -1)];

        return ['owed' => $owed, 'uninvoiced' => $uninvoiced, 'booked' => $booked, 'credit' => $credit, 'used' => $owed->plus($uninvoiced)->plus($booked)->minus($credit),
            'limit' => $merchant->billing_type === 'account' && $merchant->credit_limit !== null ? Money::of($merchant->credit_limit, $currency) : null];
    }

    /** The caller holds the lock on the merchant, so parallel bookings are counted one after the other. */
    public function assertWithin(Merchant $merchant): void
    {
        if ($merchant->billing_type !== 'account' || $merchant->credit_limit === null) {
            return;
        }

        $position = $this->position($merchant);

        if ($position['limit']->minus($position['used'])->isNegative()) {
            throw new DomainRuleViolation(__('This booking exceeds the credit limit of :limit. :used would be open.', ['limit' => $position['limit']->format(), 'used' => $position['used']->format()]));
        }
    }
}
