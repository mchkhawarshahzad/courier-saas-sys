<?php

namespace App\Modules\Finance;

use App\Core\Money\Money;
use App\Modules\Finance\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Model;

/** One entry on its way to the ledger. Lines of zero are left out. */
final class Posting
{
    /** @var list<array{account: string|LedgerAccount, party: array{0: string, 1: int}|null, amount: Money, credit: bool, branch: int|null, service: int|null}> */
    public array $lines = [];

    /**
     * @param  string  $source  with the id and the purpose it names the event; the same event posts once
     * @param  string|null  $date  the company's day; today when empty
     */
    public function __construct(
        public readonly string $source,
        public readonly int $sourceId,
        public readonly string $purpose,
        public readonly string $description,
        public readonly ?string $date = null,
    ) {}

    /** @param  array{0: string, 1: int}|null  $party */
    public function debit(string|LedgerAccount $account, Money $amount, ?array $party = null, ?int $branch = null, ?int $service = null): self
    {
        return $this->line($account, $amount, false, $party, $branch, $service);
    }

    /** @param  array{0: string, 1: int}|null  $party */
    public function credit(string|LedgerAccount $account, Money $amount, ?array $party = null, ?int $branch = null, ?int $service = null): self
    {
        return $this->line($account, $amount, true, $party, $branch, $service);
    }

    /** @return array{0: string, 1: int} */
    public static function party(string $type, Model|int $of): array
    {
        return [$type, $of instanceof Model ? (int) $of->getKey() : $of];
    }

    /** @param  array{0: string, 1: int}|null  $party */
    private function line(string|LedgerAccount $account, Money $amount, bool $credit, ?array $party, ?int $branch, ?int $service): self
    {
        if ($amount->isNegative()) {
            // A negative debit is a credit.
            $amount = Money::zero($amount->currency)->minus($amount);
            $credit = ! $credit;
        }

        if (! $amount->isZero()) {
            $this->lines[] = compact('account', 'party', 'amount', 'credit', 'branch', 'service');
        }

        return $this;
    }
}
