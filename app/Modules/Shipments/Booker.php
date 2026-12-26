<?php

namespace App\Modules\Shipments;

use App\Modules\Branches\BranchAccess;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;

/** Who books, and what follows from it. Staff choose branch, merchant and price; for everyone else these are decided for them. */
final class Booker
{
    private function __construct(public readonly ?User $user, public readonly string $name, public readonly ?Merchant $merchant, private readonly bool $staff) {}

    public static function of(User|self $who): self
    {
        if ($who instanceof self) {
            return $who;
        }

        return new self($who, $who->name, $who->type === UserType::Merchant ? $who->merchant : null, in_array($who->type, [UserType::Staff, UserType::Support], true));
    }

    public static function visitor(string $name): self
    {
        return new self(null, $name, null, false);
    }

    public function isStaff(): bool
    {
        return $this->staff;
    }

    public function isMerchant(): bool
    {
        return $this->user?->type === UserType::Merchant;
    }

    public function customerId(): ?int
    {
        return $this->user?->type === UserType::Customer ? $this->user->id : null;
    }

    public function maySetPrices(): bool
    {
        return $this->staff && $this->user->hasPermission('shipments.price');
    }

    public function sees(int $branchId): bool
    {
        return ! $this->staff || app(BranchAccess::class)->sees($this->user, $branchId);
    }
}
