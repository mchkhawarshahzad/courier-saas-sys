<?php

namespace Tests\Support;

use App\Core\Money\Money;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\CashDesk;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\LedgerAudit;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\CashTransfer;
use App\Modules\Finance\Models\MerchantBankAccount;
use App\Modules\Finance\Payments;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Str;

/** Money moved through the classes the screens use. */
trait Finance
{
    use Network;

    protected function pkr(string $amount): Money
    {
        return Money::of($amount, 'PKR');
    }

    protected function id(): string
    {
        return (string) Str::uuid();
    }

    /** What an account holds, to the cent. */
    protected function holds(Tenant $tenant, string $account, ?int $party = null): string
    {
        return $this->in($tenant, fn () => bcadd(app(Ledger::class)->balance($account, 'PKR', $party)->amount(), '0', 2));
    }

    /** @param  array<string, string>  $expected  account => amount over all parties */
    protected function assertHolds(array $expected, Tenant $tenant, string $when = ''): void
    {
        $this->assertSame($expected, array_combine(array_keys($expected), array_map(fn ($a) => $this->holds($tenant, $a), array_keys($expected))), $when);
        $this->assertBooksRight($tenant, $when);
    }

    protected function assertBooksRight(Tenant $tenant, string $when = ''): void
    {
        $this->assertSame([], $this->in($tenant, fn () => array_merge(...array_column(app(LedgerAudit::class)->run(), 'problems'))), $when);
    }

    protected function bank(Tenant $tenant, string $name = 'Main account', string $currency = 'PKR'): BankAccount
    {
        return $this->in($tenant, fn () => BankAccount::create(['name' => $name, 'bank_name' => 'Habib Bank', 'account_number' => 'PK36SCBL0000001123456702', 'currency' => $currency]));
    }

    protected function merchantBank(Tenant $tenant, Merchant $merchant, string $status = 'checked'): MerchantBankAccount
    {
        return $this->in($tenant, fn () => MerchantBankAccount::create(['merchant_id' => $merchant->id, 'currency' => 'PKR', 'holder' => $merchant->business_name, 'bank_name' => 'Meezan', 'account_number' => 'PK70MEZN0000001234567890', 'status' => $status]));
    }

    /** Out with a rider and delivered. */
    protected function delivered(Tenant $tenant, Branch $branch, Rider $rider, array $change = []): Shipment
    {
        $shipment = $this->ready($tenant, $branch, $change);
        $this->sendOut($tenant, $rider, $shipment);
        $due = $this->in($tenant, fn () => $shipment->fresh()->dueOnDelivery());
        $this->handOver($tenant, $shipment, $due->isZero() ? [] : ['collected' => $due->amount()]);

        return $shipment->refresh();
    }

    protected function handIn(Tenant $tenant, Rider $rider, Branch $branch, ?array $only = null): CashTransfer
    {
        return $this->in($tenant, fn () => app(CashDesk::class)->handOver($rider->user, $rider, $branch, 'PKR', $only, $this->id()));
    }

    /** Collected, handed in and counted. */
    protected function cashOf(Tenant $tenant, Branch $branch, Rider $rider, array $change = []): CashCollection
    {
        $shipment = $this->delivered($tenant, $branch, $rider, $change);
        $transfer = $this->handIn($tenant, $rider, $branch);
        $this->in($tenant, fn () => app(CashDesk::class)->count($this->owner($tenant), $transfer, $transfer->amount));

        return $this->in($tenant, fn () => CashCollection::query()->where('shipment_id', $shipment->id)->where('kind', 'delivery')->sole());
    }

    protected function pays(Tenant $tenant, Merchant $merchant, string $amount, Branch $into)
    {
        return $this->in($tenant, fn () => app(Payments::class)->record($this->owner($tenant), $merchant, $this->pkr($amount), $into, [], $this->id()));
    }
}
