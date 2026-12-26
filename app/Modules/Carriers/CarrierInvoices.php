<?php

namespace App\Modules\Carriers;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Carriers\Models\CarrierAccount;
use App\Modules\Carriers\Models\CarrierInvoice;
use App\Modules\Carriers\Models\CarrierInvoiceLine;
use App\Modules\Carriers\Models\CarrierShipment;
use App\Modules\Finance\Accounts;
use App\Modules\Finance\Books;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Finance\Models\Supplier;
use App\Modules\Finance\Posting;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Import\ImportFile;
use App\Tenancy\Files\TenantStorage;
use Brick\Math\BigDecimal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Compares what a carrier charges with what was agreed, parcel by parcel, and posts what was accepted. */
class CarrierInvoices
{
    private const NUMBER = ['number', 'tracking number', 'tracking no', 'shipment number', 'airway bill', 'awb', 'waybill', 'waybill number'];

    private const AMOUNT = ['amount', 'charge', 'charges', 'net', 'net amount', 'total'];

    public function __construct(private readonly Ledger $ledger, private readonly Books $books, private readonly Accounts $accounts, private readonly TenantStorage $storage, private readonly AuditLogger $audit) {}

    /** @param  array{number: string, currency: string, invoiced_on: string, tax: ?string}  $data */
    public function read(User $user, CarrierAccount $account, array $data, UploadedFile $file): CarrierInvoice
    {
        $charges = $this->charges($file->getRealPath(), strtolower($file->getClientOriginalExtension()) === 'xlsx');

        return DB::transaction(function () use ($user, $account, $data, $file, $charges) {
            CarrierAccount::query()->lockForUpdate()->findOrFail($account->id);

            if (CarrierInvoice::query()->where('account_id', $account->id)->where('live_number', $data['number'])->exists()) {
                throw new DomainRuleViolation(__('The invoice :number was added already.', ['number' => $data['number']]));
            }

            $invoice = CarrierInvoice::create([...$data, 'tax' => $data['tax'] ?? '0', 'account_id' => $account->id, 'partner_id' => $account->partner_id, 'stored_file_id' => $this->storage->store($file, 'carrier-invoices')->id, 'created_by' => $user->id]);
            $ours = CarrierShipment::query()->where('account_id', $account->id)->whereIn('number', array_map(strval(...), array_keys($charges)))->get()->keyBy('number');
            $paid = CarrierInvoiceLine::query()->whereIn('paid_handover', $ours->pluck('id'))->pluck('paid_handover')->flip();

            foreach ($charges as $number => $charged) {
                $h = $ours->get((string) $number);
                $result = match (true) {
                    ! $h => 'unknown',
                    isset($paid[$h->id]) => 'repeated',
                    $h->price === null || $h->currency !== $invoice->currency => 'no_price',
                    default => ['cheaper', 'agreed', 'dearer'][$charged->compareTo($h->price) + 1],
                };
                CarrierInvoiceLine::create([
                    'invoice_id' => $invoice->id, 'handover_id' => $h?->id, 'number' => (string) $number, 'charged' => (string) $charged, 'agreed' => $h?->currency === $invoice->currency ? $h->price : null,
                    'result' => $result, 'decision' => in_array($result, ['agreed', 'cheaper'], true) ? 'accepted' : null,
                ]);
            }

            $this->audit->record('carrier_invoice.added', "Added invoice {$invoice->number} of {$account->name}", $invoice);

            return $invoice;
        });
    }

    /** @param  array<string, string>  $decisions  line => accepted or refused */
    public function decide(User $user, CarrierInvoice $invoice, array $decisions): void
    {
        DB::transaction(function () use ($user, $invoice, $decisions) {
            $this->locked($invoice, 'open');
            $lines = $invoice->lines()->whereIn('ulid', array_keys($decisions))->get();

            foreach ($lines as $line) {
                if ($decisions[$line->ulid] === 'accepted' && $line->handover_id !== null && CarrierInvoiceLine::query()->where('paid_handover', $line->handover_id)->whereKeyNot($line->id)->exists()) {
                    throw new DomainRuleViolation(__(':number was accepted on another invoice already, so it cannot be paid again.', ['number' => $line->number]));
                }

                $line->update(['decision' => $decisions[$line->ulid]]);
            }

            $this->audit->record('carrier_invoice.decided', "Decided on {$lines->count()} lines of invoice {$invoice->number}", $invoice, [], ['by' => $user->name]);
        });
    }

    /** Only what was accepted becomes a debt: to the partner of this account, or else to a supplier. */
    public function post(User $user, CarrierInvoice $invoice, string $operationId): void
    {
        DB::transaction(function () use ($user, $invoice, $operationId) {
            $i = $this->locked($invoice, 'open');

            if ($i->lines()->whereNull('decision')->exists()) {
                throw new DomainRuleViolation(__('Decide on every line first.'));
            }

            $net = Money::of((string) $i->lines()->reorder()->where('decision', 'accepted')->sum('charged'), $i->currency);

            if ($net->isZero() || $net->isNegative()) {
                throw new DomainRuleViolation(__('Nothing was accepted. Discard the invoice instead.'));
            }

            $name = $i->account->name;
            $text = "Invoice {$i->number} of {$name}";
            $changes = ['state' => 'posted', 'accepted' => $net->plus($i->money('tax'))->amount(), 'posted_by' => $user->id, 'posted_on' => $this->ledger->today()];

            if ($i->partner_id === null) {
                $supplier = Supplier::query()->firstOrCreate(['name' => $name]);
                $changes['expense_id'] = $this->books->spend($user, $this->accounts->get('carrier_costs'), null, $supplier, null, ['description' => $text, 'spent_on' => $this->ledger->today(), 'currency' => $i->currency, 'net' => $net->amount(), 'tax' => $i->tax, 'reference' => $i->number, 'file_id' => $i->stored_file_id], $operationId)->id;
            } else {
                $this->ledger->post((new Posting('carrier_invoice', $i->id, 'posted', $text))->debit('carrier_costs', $net)->debit('tax_payable', $i->money('tax'))->credit('partner_payable', $net->plus($i->money('tax')), ['partner', $i->partner_id]));
            }

            $i->update($changes);
            $this->audit->record('carrier_invoice.posted', "Accepted {$i->money('accepted')->format()} of invoice {$i->number}", $i, ['state' => 'open'], ['state' => 'posted']);
        });
    }

    /** Taken back by an entry the other way round, while nobody has paid it. Its parcels can be charged again. */
    public function discard(User $user, CarrierInvoice $invoice, string $reason): void
    {
        DB::transaction(function () use ($user, $invoice, $reason) {
            $i = $this->locked($invoice, 'open', 'posted');

            if ($i->partner_statement_id !== null) {
                throw new DomainRuleViolation(__('It is in the statement :number. Discard that first.', ['number' => $i->statement?->number]));
            }

            $before = $i->state;
            $i->update(['state' => 'discarded']);

            if ($before === 'posted') {
                $i->expense ? $this->books->undoExpense($user, $i->expense, $reason) : $this->ledger->reverse(JournalEntry::query()->where('source_type', 'carrier_invoice')->where('source_id', $i->id)->where('purpose', 'posted')->firstOrFail(), $reason);
            }

            $i->lines()->reorder()->where('decision', 'accepted')->update(['decision' => 'refused']);
            $this->audit->record('carrier_invoice.discarded', "Discarded invoice {$i->number}", $i, ['state' => $before], ['state' => 'discarded', 'reason' => $reason]);
        });
    }

    /** @return array<array-key, BigDecimal> number => sum of its lines, because surcharges often have a line of their own */
    private function charges(string $path, bool $isExcel): array
    {
        $at = null;
        $charges = [];

        foreach (ImportFile::table($path, $isExcel) as $row => $cells) {
            if ($at === null) {
                $names = array_map(fn ($c) => trim(strtolower((string) preg_replace('/[^\pL\pN]+/u', ' ', $c))), $cells);
                $find = fn (array $known) => array_key_first(array_filter($names, fn ($n) => in_array($n, $known, true)));
                $at = [$find(self::NUMBER), $find(self::AMOUNT)];

                if (in_array(null, $at, true)) {
                    throw new DomainRuleViolation(__('The first row needs the headings "Number" and "Amount".'));
                }

                continue;
            }

            $number = mb_substr(trim($cells[$at[0]] ?? ''), 0, 60);
            $amount = str_replace([',', ' ', "\u{A0}"], '', $cells[$at[1]] ?? '');

            if ($number === '' || ! preg_match('/^-?\d{1,12}(\.\d{1,4})?0*\z/', $amount)) {
                throw new DomainRuleViolation(__('Row :row needs a number and an amount such as 1250.50.', ['row' => $row]));
            }

            $charges[$number] = BigDecimal::of($amount)->plus($charges[$number] ?? 0)->strippedOfTrailingZeros();
        }

        return $charges;
    }

    private function locked(CarrierInvoice $invoice, string ...$states): CarrierInvoice
    {
        $i = CarrierInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

        return in_array($i->state, $states, true) ? $i : throw new DomainRuleViolation(__('Someone else changed this invoice in the meantime. Load the page again.'));
    }
}
