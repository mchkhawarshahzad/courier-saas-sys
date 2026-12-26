<?php

namespace App\Modules\Finance\Http;

use App\Core\Audit\AuditLogger;
use App\Modules\Branches\BranchAccess;
use App\Modules\Finance\Accounts;
use App\Modules\Finance\Books;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\LedgerAudit;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\FinanceSettings;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Finance\Models\LedgerAccount;
use App\Modules\Finance\Models\LedgerBalance;
use App\Modules\Finance\Models\Supplier;
use App\Modules\Finance\Places;
use App\Modules\Pricing\PriceBook;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Accounts, journal, expenses and banks of the company. */
class BooksController
{
    public function __construct(private readonly Books $books, private readonly Ledger $ledger, private readonly Accounts $accounts, private readonly Places $places, private readonly TenantContext $context, private readonly AuditLogger $audit) {}

    public function index(): View
    {
        $this->accounts->install();
        $sums = LedgerBalance::query()->toBase()->groupBy('ledger_account_id')->selectRaw('ledger_account_id, SUM(base_amount) as amount')->pluck('amount', 'ledger_account_id');

        return view('tenant.books.index', ['groups' => LedgerAccount::query()->orderBy('code')->get()->groupBy('type'), 'sums' => $sums, 'currency' => $this->context->tenantOrFail()->currency]);
    }

    public function saveAccount(Request $request, ?LedgerAccount $account = null): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:12', Rule::unique('ledger_accounts')->where('tenant_id', $this->context->idOrFail())->ignore($account?->id)], 'name' => ['required', 'string', 'max:80'],
            'type' => [$account?->exists ? 'exclude' : 'required', Rule::in(['asset', 'liability', 'equity', 'income', 'expense'])], 'is_active' => ['nullable', 'boolean'],
        ]);
        $account ??= new LedgerAccount;
        // The accounts the program posts to can be renamed, not switched off.
        $account->fill([...$data, 'is_active' => ! $account->exists || $account->purpose !== null || (bool) ($data['is_active'] ?? false)]);
        $account->save();
        $this->audit->recordChanges('ledger.account', "Changed the account {$account->code}", $account);

        return back()->with('status', __('Account saved.'));
    }

    public function journal(Request $request): View
    {
        $filters = $request->validate(['account' => ['nullable', 'string', 'size:26'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'q' => ['nullable', 'string', 'max:80']]);
        $entries = JournalEntry::query()->with('lines')->when($filters['account'] ?? null, fn ($q, $v) => $q->whereHas('lines', fn ($q) => $q->whereHas('account', fn ($q) => $q->where('ulid', $v))))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('entry_date', '>=', $v))->when($filters['to'] ?? null, fn ($q, $v) => $q->where('entry_date', '<=', $v))
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('description', 'like', '%'.addcslashes($v, '%_\\').'%')->when(ctype_digit($v), fn ($q) => $q->orWhere('number', $v))));

        return view('tenant.books.journal', ['filters' => array_filter($filters), 'entries' => $entries->orderByDesc('number')->paginate(50)->withQueryString(), 'accounts' => LedgerAccount::query()->orderBy('code')->get(), 'currency' => $this->context->tenantOrFail()->currency]);
    }

    public function entry(JournalEntry $entry): View
    {
        return view('tenant.books.entry', ['e' => $entry->load('lines.account', 'lines.branch', 'original', 'reversal'), 'names' => $this->names($entry), 'currency' => $this->context->tenantOrFail()->currency]);
    }

    public function create(Request $request): View
    {
        return view('tenant.books.create', [
            'accounts' => LedgerAccount::query()->where('is_active', true)->where(fn ($q) => $q->whereNull('party')->orWhereIn('purpose', ['bank', 'branch_cash']))->orderBy('code')->get(), 'holders' => $this->places->options($request->user()),
            'currencies' => (new PriceBook($this->context))->currencies(), 'today' => $this->ledger->today(), 'operation' => (string) Str::uuid(), 'banks' => BankAccount::query()->where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'], 'description' => ['required', 'string', 'max:200'], 'currency' => ['required', 'string', 'size:3'], 'operation_id' => ['required', 'uuid'], 'lines' => ['required', 'array', 'min:2', 'max:60'],
            'lines.*.account' => ['required', 'string', 'size:26'], 'lines.*.holder' => ['nullable', 'string', 'max:40'], 'lines.*.debit' => ['nullable', 'decimal:0,4', 'min:0', 'max:999999999999'], 'lines.*.credit' => ['nullable', 'decimal:0,4', 'min:0', 'max:999999999999'],
        ], attributes: ['lines.*.account' => __('account'), 'lines.*.debit' => __('debit'), 'lines.*.credit' => __('credit')]);
        $accounts = LedgerAccount::query()->get()->keyBy('ulid');
        $entry = $this->books->enter($request->user(), array_values(array_map(fn ($l) => [
            'account' => $accounts[$l['account']] ?? abort(422), 'holder' => ($accounts[$l['account']]->party ?? null) ? $this->places->find($request->user(), $l['holder'] ?? null) : null, 'debit' => ($l['debit'] ?? '') ?: '0', 'credit' => ($l['credit'] ?? '') ?: '0',
        ], $data['lines'])), $data['currency'], $data['description'], $data['date'], $data['operation_id']);

        return redirect()->route('tenant.books.entry', $entry)->with('status', __('Posted.'));
    }

    public function move(Request $request): RedirectResponse
    {
        $data = $request->validate(['from' => ['required', 'string', 'size:26'], 'to' => ['required', 'string', 'size:26'], 'out' => ['required', 'decimal:0,4', 'gt:0', 'max:999999999999'], 'in' => ['nullable', 'decimal:0,4', 'gt:0', 'max:999999999999'], 'date' => ['required', 'date_format:Y-m-d'], 'description' => ['required', 'string', 'max:200'], 'operation_id' => ['required', 'uuid']]);
        $bank = fn (string $ulid) => BankAccount::query()->where('is_active', true)->where('ulid', $ulid)->firstOrFail();
        $entry = $this->books->moveBetweenBanks($request->user(), $bank($data['from']), $bank($data['to']), $data['out'], $data['in'] ?? $data['out'], $data['date'], $data['description'], $data['operation_id']);

        return redirect()->route('tenant.books.entry', $entry)->with('status', __('Posted.'));
    }

    public function reverse(Request $request, JournalEntry $entry): RedirectResponse
    {
        $reversal = $this->books->reverse($request->user(), $entry, $request->validate(['reason' => ['required', 'string', 'max:200']])['reason']);

        return redirect()->route('tenant.books.entry', $reversal)->with('status', __('Reversed.'));
    }

    public function expenses(Request $request, BranchAccess $access): View
    {
        $filters = $request->validate(['view' => ['nullable', Rule::in(['all', 'unpaid'])], 'account' => ['nullable', 'string', 'size:26']]);

        return view('tenant.books.expenses', [
            'filters' => array_filter($filters), 'expenses' => Expense::query()->with('account', 'branch', 'supplier', 'bankAccount', 'file')->when(($filters['view'] ?? null) === 'unpaid', fn ($q) => $q->where('paid_from', 'unpaid')->whereNull('paid_on')->where('is_reversed', false))
                ->when($filters['account'] ?? null, fn ($q, $v) => $q->whereHas('account', fn ($q) => $q->where('ulid', $v)))->orderByDesc('spent_on')->orderByDesc('id')->paginate(25)->withQueryString(),
            'accounts' => LedgerAccount::query()->where('type', 'expense')->whereNull('purpose')->where('is_active', true)->orderBy('code')->get(), 'branches' => $access->workplaces($request->user()), 'suppliers' => Supplier::query()->where('is_active', true)->orderBy('name')->get(),
            'sources' => $this->places->options($request->user()), 'currencies' => (new PriceBook($this->context))->currencies(), 'today' => $this->ledger->today(), 'operation' => (string) Str::uuid(),
        ]);
    }

    public function spend(Request $request, BranchAccess $access, TenantStorage $storage): RedirectResponse
    {
        $data = $request->validate([
            'account' => ['required', 'string', 'size:26'], 'branch' => ['nullable', 'string', 'size:26'], 'supplier' => ['nullable', 'string', 'max:120'], 'description' => ['required', 'string', 'max:191'], 'spent_on' => ['required', 'date_format:Y-m-d'], 'currency' => ['required', 'string', 'size:3'],
            'net' => ['required', 'decimal:0,4', 'gt:0', 'max:999999999999'], 'tax' => ['nullable', 'decimal:0,4', 'min:0', 'max:999999999999'], 'from' => ['nullable', 'string'], 'reference' => ['nullable', 'string', 'max:80'], 'receipt' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:8192'], 'operation_id' => ['required', 'uuid'],
        ]);
        $branch = ($data['branch'] ?? null) ? ($access->workplaces($request->user())->firstWhere('ulid', $data['branch']) ?? abort(422)) : null;
        $from = ($data['from'] ?? null) ? $this->places->find($request->user(), $data['from']) : null;
        $account = LedgerAccount::query()->where('ulid', $data['account'])->firstOrFail();

        if (! Expense::query()->where('operation_id', $data['operation_id'])->exists()) {
            DB::transaction(function () use ($request, $data, $account, $branch, $from, $storage) {
                $supplier = filled($data['supplier'] ?? null) ? Supplier::query()->firstOrCreate(['name' => trim($data['supplier'])]) : null;
                $file = $request->file('receipt') ? $storage->store($request->file('receipt'), 'receipts') : null;
                $this->books->spend($request->user(), $account, $branch, $supplier, $from, [...$data, 'file_id' => $file?->id], $data['operation_id']);
            });
        }

        return back()->with('status', __('Expense recorded.'));
    }

    public function receipt(Expense $expense, TenantStorage $storage): StreamedResponse
    {
        return $storage->download($expense->file ?? abort(404));
    }

    public function payBill(Request $request, Expense $expense): RedirectResponse
    {
        $data = $request->validate(['from' => ['required', 'string'], 'reference' => ['nullable', 'string', 'max:80'], 'paid_on' => ['required', 'date_format:Y-m-d']]);
        $this->books->payBill($request->user(), $expense, $this->places->find($request->user(), $data['from']), $data['reference'] ?? null, $data['paid_on']);

        return back()->with('status', __('Bill paid.'));
    }

    public function undoExpense(Request $request, Expense $expense): RedirectResponse
    {
        $this->books->undoExpense($request->user(), $expense, $request->validate(['reason' => ['required', 'string', 'max:200']])['reason']);

        return back()->with('status', __('Reversed.'));
    }

    public function banks(): View
    {
        $balances = LedgerBalance::query()->with('account')->where('ledger_account_id', $this->accounts->get('bank')->id)->get()->keyBy(fn (LedgerBalance $b) => $b->party_id);

        return view('tenant.books.banks', ['banks' => BankAccount::query()->orderBy('name')->get(), 'balances' => $balances, 'currencies' => (new PriceBook($this->context))->currencies(), 'settings' => FinanceSettings::current(), 'yesterday' => now($this->context->tenantOrFail()->timezone)->subDay()->toDateString()]);
    }

    public function saveBank(Request $request, ?BankAccount $bank = null): RedirectResponse
    {
        $bank ??= new BankAccount;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('bank_accounts')->where('tenant_id', $this->context->idOrFail())->ignore($bank->id)], 'bank_name' => ['required', 'string', 'max:120'], 'account_number' => ['required', 'string', 'max:60'],
            'currency' => [$bank->exists ? 'exclude' : 'required', Rule::in((new PriceBook($this->context))->currencies())], 'is_active' => ['nullable', 'boolean'],
        ]);
        $new = ! $bank->exists;
        $bank->fill([...$data, 'is_active' => $new || (bool) ($data['is_active'] ?? false)])->save();
        $this->audit->record('bank.saved', ($new ? 'Added' : 'Changed')." the bank account {$bank->name}", $bank);

        return back()->with('status', __('Bank account saved.'));
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate(['settle_after' => ['required', Rule::in(['counted', 'reconciled'])], 'payment_days' => ['required', 'integer', 'min:0', 'max:365'], 'invoice_note' => ['nullable', 'string', 'max:500'], 'tax_number' => ['nullable', 'string', 'max:60']]);
        $settings = FinanceSettings::current()->fill($data);
        $settings->save();
        $this->audit->recordChanges('finance.settings', 'Changed the finance settings', $settings);

        return back()->with('status', __('Settings saved.'));
    }

    public function close(Request $request): RedirectResponse
    {
        $day = $request->validate(['closed_through' => ['required', 'date_format:Y-m-d']])['closed_through'];
        $this->ledger->close($day);
        $this->audit->record('finance.closed', "Closed the books through {$day}");

        return back()->with('status', __('No entry can have a date up to :day any more.', ['day' => $day]));
    }

    public function check(LedgerAudit $audit): View
    {
        return view('tenant.books.check', ['checks' => $audit->run(), 'entries' => JournalEntry::query()->count(), 'last' => JournalEntry::query()->orderByDesc('number')->first()]);
    }

    /** @return array<string, string> names of the merchants, riders, banks and others in the lines */
    private function names(JournalEntry $entry): array
    {
        $names = [];

        foreach ($entry->lines->whereNotNull('party_type')->groupBy('party_type') as $type => $lines) {
            [$table, $column] = ['merchant' => ['merchants', 'business_name'], 'branch' => ['branches', 'name'], 'bank' => ['bank_accounts', 'name'], 'supplier' => ['suppliers', 'name'], 'sender' => ['shipments', 'tracking_no'], 'rider' => ['riders', ''], 'partner' => ['partners', 'name']][$type];
            $query = DB::table($table)->where("{$table}.tenant_id", $entry->tenant_id)->whereIn("{$table}.id", $lines->pluck('party_id'));
            $found = $type === 'rider' ? $query->join('users', 'users.id', '=', 'riders.user_id')->pluck('users.name', 'riders.id') : $query->pluck($column, 'id');

            foreach ($found as $id => $name) {
                $names["{$type}.{$id}"] = $name;
            }
        }

        return $names;
    }
}
