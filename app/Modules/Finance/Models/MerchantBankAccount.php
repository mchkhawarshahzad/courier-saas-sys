<?php

namespace App\Modules\Finance\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\OfMerchant;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** @property Carbon|null $checked_at */
class MerchantBankAccount extends Model
{
    use BelongsToTenant, HasPublicId, OfMerchant;

    protected $guarded = [];

    protected $attributes = ['status' => 'pending'];

    public const STATES = ['pending' => ['Being checked', 'warn'], 'checked' => ['Checked', 'good'], 'rejected' => ['Not accepted', 'bad'], 'retired' => ['No longer used', 'mute']];

    protected $casts = ['account_number' => 'encrypted', 'checked_at' => 'datetime'];

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    /** Enough to recognise it, not to misuse it. */
    public function masked(): string
    {
        return '•••• '.substr($this->account_number, -4);
    }
}
