<?php

namespace App\Modules\Finance;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Finance\Models\FinanceSettings;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Finance\Models\LedgerAccount;
use App\Modules\Finance\Models\LedgerBalance;
use App\Modules\Identity\Actor;
use App\Modules\Pricing\PriceBook;
use App\Modules\Pricing\Quoter;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The only code that writes to the ledger. Every entry balances, is numbered
 * without gaps, holds a hash over itself and the entry before, and never changes.
 */
class Ledger
{
    public function __construct(private readonly TenantContext $context, private readonly Accounts $accounts) {}

    /** Posts an entry, or returns the one posted for the same event before. Null when there is nothing to post. */
    public function post(Posting $posting): ?JournalEntry
    {
        if ($posting->lines === []) {
            return null;
        }

        return $this->write($posting->source, $posting->sourceId, $posting->purpose, $posting->description, $posting->date, null, fn () => $this->value($posting));
    }

    /** Mirrors an entry, with the exact amounts it had. */
    public function reverse(JournalEntry $entry, string $reason): JournalEntry
    {
        if ($entry->reversal_of_id !== null) {
            throw new DomainRuleViolation(__('A reversal cannot be reversed. Post the entry again instead.'));
        }

        /** @var JournalEntry */
        return $this->write('entry', $entry->id, 'reversal', mb_substr(__('Reversal of :number: :reason', ['number' => $entry->number, 'reason' => $reason]), 0, 255), null, $entry->id, fn () => $entry->lines()->with('account')->get()
            ->map(fn ($l) => [
                'account' => $l->account, 'party' => $l->party_type === null ? null : [$l->party_type, (int) $l->party_id], 'branch' => $l->branch_id, 'service' => $l->service_type_id, 'currency' => $l->currency,
                'amount' => BigDecimal::of($l->credit)->minus($l->debit), 'base' => BigDecimal::of($l->base_credit)->minus($l->base_debit),
            ])->all());
    }

    /** What an account holds, seen from its own side: money in a till and a debt to a merchant are both positive. */
    public function balance(string $purpose, string $currency, ?int $partyId = null, ?string $partyType = null, bool $lock = false): Money
    {
        $account = $this->accounts->get($purpose);
        $sum = LedgerBalance::query()->where('ledger_account_id', $account->id)->where('currency', $currency)
            ->when($partyId !== null, fn ($q) => $q->where('party_id', $partyId)->where('party_type', $partyType ?? $account->party))->when($lock, fn ($q) => $q->lockForUpdate())->sum('amount');
        $money = Money::of((string) $sum, $currency);

        return $account->isDebit() ? $money : Money::zero($currency)->minus($money);
    }

    /** Stops postings on and before this day. */
    public function close(string $through): void
    {
        DB::transaction(function () use ($through) {
            $this->head();

            if ($through >= $this->today()) {
                throw new DomainRuleViolation(__('Only days that are over can be closed.'));
            }

            FinanceSettings::current()->update(['closed_through' => $through]);
        });
    }

    public function today(): string
    {
        return now($this->context->tenantOrFail()->timezone)->toDateString();
    }

    /** The text whose hash protects an entry. */
    public static function fingerprint(JournalEntry $entry): string
    {
        $lines = $entry->lines->sortBy('line_no')->map(fn ($l) => [
            (int) $l->line_no, (int) $l->ledger_account_id, $l->party_type, $l->party_id === null ? null : (int) $l->party_id, $l->branch_id === null ? null : (int) $l->branch_id, $l->service_type_id === null ? null : (int) $l->service_type_id,
            $l->currency, (string) $l->debit, (string) $l->credit, (string) $l->base_debit, (string) $l->base_credit,
        ])->values()->all();

        return json_encode([
            (int) $entry->tenant_id, (int) $entry->number, $entry->entry_date->toDateString(), $entry->description, $entry->source_type, (int) $entry->source_id, $entry->purpose,
            $entry->reversal_of_id === null ? null : (int) $entry->reversal_of_id, $entry->posted_by === null ? null : (int) $entry->posted_by, $entry->actor_name, $entry->created_at->getTimestamp(), $lines,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param  callable(): list<array<string, mixed>>  $lines  worked out once the ledger is locked */
    private function write(string $source, int $sourceId, string $purpose, string $description, ?string $date, ?int $reversalOf, callable $lines): JournalEntry
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Post inside the transaction of the event itself.');
        }

        $head = $this->head();
        $done = JournalEntry::query()->where('source_type', $source)->where('source_id', $sourceId)->where('purpose', $purpose)->lockForUpdate()->first();

        if ($done) {
            return $done;
        }

        $date ??= $this->today();
        $closed = FinanceSettings::query()->sharedLock()->first()?->closed_through?->toDateString();

        if ($closed !== null && $date <= $closed) {
            throw new DomainRuleViolation(__('The books are closed up to :day. Choose a later date.', ['day' => $closed]));
        }

        if ($date > $this->today()) {
            throw new DomainRuleViolation(__('An entry cannot have a date in the future.'));
        }

        $rows = $this->settleRests($lines(), $reversalOf !== null);
        $entry = new JournalEntry([
            'ulid' => (string) Str::ulid(), 'tenant_id' => $this->context->idOrFail(), 'number' => $head->last_number + 1, 'entry_date' => $date, 'description' => mb_substr($description, 0, 255), 'source_type' => $source, 'source_id' => $sourceId, 'purpose' => $purpose,
            'reversal_of_id' => $reversalOf, 'posted_by' => ($actor = Actor::current())?->id, 'actor_name' => mb_substr($actor->name ?? __('System'), 0, 120), 'previous_hash' => $head->last_hash, 'created_at' => now()->startOfSecond(),
        ]);
        $entry->setRelation('lines', $entry->newCollection(array_map(fn ($row, $i) => new Models\JournalLine([
            'tenant_id' => $entry->tenant_id, 'line_no' => $i + 1, 'ledger_account_id' => $row['account']->id, 'party_type' => $row['party'][0] ?? null, 'party_id' => $row['party'][1] ?? null,
            'branch_id' => $row['branch'], 'service_type_id' => $row['service'], 'currency' => $row['currency'], ...$this->sides('', $row['amount']), ...$this->sides('base_', $row['base']),
        ]), $rows, array_keys($rows))));
        $entry->hash = hash('sha256', $head->last_hash.self::fingerprint($entry));
        $entry->save();
        DB::table('journal_lines')->insert($entry->lines->map(fn ($l) => [...$l->getAttributes(), 'journal_entry_id' => $entry->id])->all());
        DB::table('ledger_heads')->where('tenant_id', $entry->tenant_id)->update(['last_number' => $entry->number, 'last_hash' => $entry->hash]);

        return $entry;
    }

    private function head(): object
    {
        $find = fn () => DB::table('ledger_heads')->where('tenant_id', $this->context->idOrFail())->lockForUpdate()->first();

        return $find() ?? tap(null, fn () => $this->accounts->install()) ?? $find() ?? throw new LogicException('The ledger could not be set up.');
    }

    /**
     * Gives every line its value in the base currency and raises the balances.
     * What enters a balance has the value of the day; what leaves takes the average value of the balance with it.
     *
     * @return list<array{account: LedgerAccount, party: array{0: string, 1: int}|null, branch: int|null, service: int|null, currency: string, amount: BigDecimal, base: BigDecimal}>
     */
    private function value(Posting $posting): array
    {
        $base = $this->context->tenantOrFail()->currency;
        $sums = $rows = [];
        $book = null;

        foreach ($posting->lines as $line) {
            $account = is_string($line['account']) ? $this->accounts->get($line['account']) : $line['account'];

            if (($account->party !== null) !== ($line['party'] !== null)) {
                throw new LogicException("The account {$account->code} ".($account->party ? 'needs' : 'has no').' party.');
            }

            $currency = $line['amount']->currency;
            $amount = BigDecimal::of($line['amount']->amount())->multipliedBy($line['credit'] ? -1 : 1);
            $sums[$currency] = ($sums[$currency] ?? BigDecimal::zero())->plus($amount);
            $value = $amount;

            if ($currency !== $base) {
                $book ??= new PriceBook($this->context, $posting->date);
                $balance = $account->party === null && in_array($account->type, ['income', 'expense', 'equity'], true) ? null : $this->locked($account, $line['party'], $currency);
                $value = $this->valueOf($amount, $balance, $book->factor($currency, $base), $base);
            }

            $rows[] = $row = ['account' => $account, 'party' => $line['party'], 'branch' => $line['branch'], 'service' => $line['service'], 'currency' => $currency, 'amount' => $amount, 'base' => $value];
            $this->raise($row);
        }

        if (count($sums) === 1 && ! reset($sums)->isZero()) {
            throw new LogicException("Debits and credits of \"{$posting->description}\" differ by ".reset($sums).'.');
        }

        return $rows;
    }

    private function valueOf(BigDecimal $amount, ?LedgerBalance $balance, BigDecimal $rate, string $base): BigDecimal
    {
        $today = fn (BigDecimal $of) => BigDecimal::of(Quoter::round($of->multipliedBy($rate), $base)->amount());
        $held = BigDecimal::of($balance->amount ?? '0');

        if ($balance === null || $held->isZero() || $held->getSign() === $amount->getSign()) {
            return $today($amount);
        }

        $carried = BigDecimal::of($balance->base_amount);

        if ($amount->abs()->isGreaterThanOrEqualTo($held->abs())) {
            // The balance is used up; what goes beyond it has today's value.
            return $carried->negated()->plus($today($amount->plus($held)));
        }

        return BigDecimal::of(Quoter::round($carried->multipliedBy($amount)->dividedBy($held, 8, RoundingMode::HalfUp), $base)->amount());
    }

    /**
     * Posts the difference between the values of both sides as exchange gain or loss, and takes away what is left of a value when the amount is zero.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function settleRests(array $rows, bool $mirrored): array
    {
        $base = $this->context->tenantOrFail()->currency;

        if ($mirrored) {
            foreach ($rows as $row) {
                $this->raise($row);
            }

            foreach ($rows as $row) {
                $left = $row['currency'] === $base ? null : $this->locked($row['account'], $row['party'], $row['currency']);

                if ($left && BigDecimal::of($left->amount)->isZero() && ! BigDecimal::of($left->base_amount)->isZero()) {
                    $rows[] = $rest = [...$row, 'amount' => BigDecimal::zero(), 'base' => BigDecimal::of($left->base_amount)->negated()];
                    $this->raise($rest);
                }
            }
        }

        $difference = array_reduce($rows, fn (BigDecimal $sum, array $row) => $sum->plus($row['base']), BigDecimal::zero());

        if (! $difference->isZero()) {
            $rows[] = $row = ['account' => $this->accounts->get('exchange'), 'party' => null, 'branch' => null, 'service' => null, 'currency' => $base, 'amount' => $difference->negated(), 'base' => $difference->negated()];
            $this->raise($row);
        }

        return $rows;
    }

    /** @param  array<string, mixed>  $row */
    private function raise(array $row): void
    {
        $balance = $this->locked($row['account'], $row['party'], $row['currency']);
        $new = BigDecimal::of($balance->amount)->plus($row['amount']);
        $purpose = $row['account']->purpose;

        // Only a movement in that direction can break the rule, so an old problem never blocks its repair.
        if (isset(Accounts::COVERED[$purpose]) && $new->getSign() === ($row['account']->isDebit() ? -1 : 1) && $row['amount']->getSign() === $new->getSign()) {
            throw new DomainRuleViolation(__(Accounts::COVERED[$purpose]));
        }

        LedgerBalance::query()->whereKey($balance->id)->update(['amount' => (string) $new, 'base_amount' => (string) BigDecimal::of($balance->base_amount)->plus($row['base'])]);
    }

    /** @param  array{0: string, 1: int}|null  $party */
    private function locked(LedgerAccount $account, ?array $party, string $currency): LedgerBalance
    {
        $key = ['ledger_account_id' => $account->id, 'party_type' => $party[0] ?? '', 'party_id' => $party[1] ?? 0, 'currency' => $currency];

        return LedgerBalance::query()->where($key)->lockForUpdate()->first() ?? LedgerBalance::create([...$key, 'amount' => '0', 'base_amount' => '0']);
    }

    /** @return array<string, string> */
    private function sides(string $prefix, BigDecimal $amount): array
    {
        $size = (string) $amount->abs()->toScale(4);

        return $amount->isNegative() ? ["{$prefix}debit" => '0.0000', "{$prefix}credit" => $size] : ["{$prefix}debit" => $size, "{$prefix}credit" => '0.0000'];
    }
}
