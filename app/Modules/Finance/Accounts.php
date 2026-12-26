<?php

namespace App\Modules\Finance;

use App\Modules\Finance\Models\LedgerAccount;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** The accounts the program posts to. A company may rename them and add its own for expenses, equity and income. */
class Accounts
{
    /**
     * purpose => code, name, type, party. The party says whose balance a line belongs to.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3?: string}>
     */
    public const SYSTEM = [
        'branch_cash' => ['1000', 'Branch cash', 'asset', 'branch'],
        'awaiting_count' => ['1010', 'Cash awaiting count', 'asset', 'branch'],
        'cash_in_transit' => ['1020', 'Cash on the way', 'asset', 'branch'],
        'bank' => ['1050', 'Bank', 'asset', 'bank'],
        'rider_cash' => ['1100', 'Rider cash', 'asset', 'rider'],
        'rider_differences' => ['1110', 'Rider differences', 'asset', 'rider'],
        'partner_cash' => ['1120', 'Cash with delivery partners', 'asset', 'partner'],
        'uninvoiced' => ['1200', 'Uninvoiced charges', 'asset', 'merchant'],
        'receivables' => ['1210', 'Receivables', 'asset', 'merchant'],
        'cod_payable' => ['2000', 'COD payable', 'liability', 'merchant'],
        'settlements_payable' => ['2010', 'Settlements payable', 'liability', 'merchant'],
        'merchant_credit' => ['2020', 'Merchant credit', 'liability', 'merchant'],
        'reserved' => ['2030', 'Reserved for shipments', 'liability', 'merchant'],
        'suppliers' => ['2100', 'Suppliers', 'liability', 'supplier'],
        'rider_pay' => ['2110', 'Rider pay', 'liability', 'rider'],
        'partner_payable' => ['2120', 'Partners payable', 'liability', 'partner'],
        'tax_payable' => ['2200', 'Tax payable', 'liability'],
        'opening' => ['3000', 'Opening equity', 'equity'],
        'shipping_income' => ['4000', 'Shipping income', 'income'],
        'return_income' => ['4010', 'Return charges', 'income'],
        'other_income' => ['4100', 'Other income', 'income'],
        'rider_commission' => ['5000', 'Rider commission', 'expense'],
        'partner_commission' => ['5010', 'Partner commission', 'expense'],
        'carrier_costs' => ['5020', 'Carrier costs', 'expense'],
        'claims' => ['5030', 'Compensation for claims', 'expense'],
        'cash_differences' => ['5900', 'Cash differences', 'expense'],
        'exchange' => ['5910', 'Exchange gain or loss', 'expense'],
        'adjustments' => ['5920', 'Adjustments', 'expense'],
    ];

    /** Ready to use for expenses. The company can change them. */
    private const EXPENSES = ['5100' => 'Fuel', '5110' => 'Vehicle repairs', '5200' => 'Salaries', '5300' => 'Rent and utilities', '5400' => 'Packaging', '5500' => 'Office', '5600' => 'Bank charges'];

    /** Balances that cannot go below zero, with what to say when they would. */
    public const COVERED = [
        'branch_cash' => 'The till of this branch does not hold that much.',
        'awaiting_count' => 'This cash has already been counted.',
        'cash_in_transit' => 'This cash has already arrived.',
        'rider_cash' => 'The rider does not hold that much.',
        'merchant_credit' => 'The prepaid balance does not cover this.',
        'reserved' => 'This amount is no longer reserved.',
        'cod_payable' => 'More than was collected cannot be paid out.',
        'settlements_payable' => 'More than was approved cannot be paid out.',
    ];

    /** @var array<int, array<string, LedgerAccount>> by company and purpose */
    private array $known = [];

    public function __construct(private readonly TenantContext $context) {}

    /** Safe to run again. */
    public function install(): void
    {
        $tenant = $this->context->idOrFail();

        // Until claims were paid by the system, this one was kept by hand. Unless it was changed, it stays the one for claims.
        if (LedgerAccount::query()->where('purpose', 'claims')->doesntExist()) {
            LedgerAccount::query()->whereNull('purpose')->where('code', '5800')->where('name', 'Compensation and claims')->update(['purpose' => 'claims', 'is_active' => true]);
        }

        foreach (self::SYSTEM as $purpose => [$code, $name, $type]) {
            LedgerAccount::query()->firstOrCreate(['purpose' => $purpose], ['code' => $code, 'name' => $name, 'type' => $type, 'party' => self::SYSTEM[$purpose][3] ?? null]);
        }

        if (LedgerAccount::query()->whereNull('purpose')->doesntExist()) {
            foreach (self::EXPENSES as $code => $name) {
                LedgerAccount::create(['code' => (string) $code, 'name' => $name, 'type' => 'expense']);
            }
        }

        DB::table('ledger_heads')->insertOrIgnore(['tenant_id' => $tenant]);
        Models\FinanceSettings::current();
        unset($this->known[$tenant]);
    }

    public function get(string $purpose): LedgerAccount
    {
        $known = &$this->known[$this->context->idOrFail()];
        $known ??= LedgerAccount::query()->whereNotNull('purpose')->get()->keyBy('purpose')->all();

        return $known[$purpose];
    }
}
