<?php

namespace App\Modules\Finance;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Identity\Models\User;

/** Tills and bank accounts in one list, written as "branch:…" and "bank:…". */
class Places
{
    public function __construct(private readonly BranchAccess $access) {}

    /** @return array<string, string> */
    public function options(User $user, bool $branches = true, bool $banks = true, ?string $currency = null): array
    {
        $list = [];

        foreach ($branches ? $this->access->workplaces($user) : [] as $b) {
            $list["branch:{$b->ulid}"] = __('Till of :branch', ['branch' => $b->title()]);
        }

        foreach ($banks ? BankAccount::query()->where('is_active', true)->when($currency, fn ($q) => $q->where('currency', $currency))->orderBy('name')->get() : [] as $a) {
            $list["bank:{$a->ulid}"] = $a->title();
        }

        return $list;
    }

    public function find(User $user, ?string $value): Branch|BankAccount
    {
        [$kind, $ulid] = [...explode(':', (string) $value, 2), ''];

        return match ($kind) {
            'branch' => $this->access->workplaces($user)->firstWhere('ulid', $ulid),
            'bank' => BankAccount::query()->where('is_active', true)->where('ulid', $ulid)->first(),
            default => null,
        } ?? throw new DomainRuleViolation(__('Choose a till or bank account.'));
    }
}
