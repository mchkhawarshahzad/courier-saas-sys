<?php

namespace App\Modules\Merchants\Models;

use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** Records of one merchant: whoever sees the merchant sees them. */
trait OfMerchant
{
    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $column = $query->qualifyColumn('merchant_id');
        $query->where(fn ($q) => $q->whereIn($column, Merchant::query()->visibleTo($user)->select('id'))->when($user->type === UserType::Staff, fn ($q) => $q->orWhereNull($column)));
    }
}
