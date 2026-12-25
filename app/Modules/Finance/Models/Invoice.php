<?php

namespace App\Modules\Finance\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Core\Support\LocalTime;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\OfMerchant;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * An invoice, or a note that lowers or raises one. Its amounts never change after issue; "settled" follows the payments.
 *
 * @property Carbon $issued_on
 * @property Carbon|null $due_on
 * @property Carbon|null $period_from
 * @property Carbon|null $period_to
 */
class Invoice extends Model
{
    use BelongsToTenant, HasPublicId, OfMerchant;

    protected $guarded = [];

    protected $attributes = ['settled' => '0.0000'];

    public const KINDS = ['invoice' => 'Invoice', 'credit_note' => 'Credit note', 'debit_note' => 'Debit note'];

    protected $casts = ['issued_on' => 'date', 'due_on' => 'date', 'period_from' => 'date', 'period_to' => 'date', 'net' => 'decimal:4', 'tax' => 'decimal:4', 'total' => 'decimal:4', 'settled' => 'decimal:4'];

    protected static function booted(): void
    {
        static::updating(fn (self $invoice) => array_diff(array_keys($invoice->getDirty()), ['settled', 'updated_at']) === [] ? null : throw new LogicException('An issued document cannot be changed.'));
        static::deleting(fn () => throw new LogicException('An issued document cannot be deleted.'));
    }

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return BelongsTo<self, $this> */
    public function relatesTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'relates_to_id');
    }

    /** @return HasMany<self, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(self::class, 'relates_to_id')->orderBy('id');
    }

    /** @return HasMany<InvoiceItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class)->orderBy('position');
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /**
     * Still to be paid.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->where('kind', '!=', 'credit_note')->whereColumn('settled', '<', 'total');
    }

    public function open(): Money
    {
        return $this->kind === 'credit_note' ? Money::zero($this->currency) : $this->money('total')->minus($this->money('settled'));
    }

    /** @return array{0: string, 1: string} label and tone */
    public function state(): array
    {
        return match (true) {
            $this->kind === 'credit_note' => ['Credited', 'mute'],
            $this->open()->isZero() => ['Paid', 'good'],
            $this->due_on !== null && $this->due_on->toDateString() < now(LocalTime::timezone())->toDateString() => ['Overdue', 'bad'],
            $this->money('settled')->isZero() => ['Open', 'info'],
            default => ['Partly paid', 'warn'],
        };
    }

    public function money(string $column): Money
    {
        return Money::of($this->getAttribute($column), $this->currency);
    }
}
