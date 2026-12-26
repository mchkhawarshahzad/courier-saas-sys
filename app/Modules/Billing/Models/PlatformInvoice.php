<?php

namespace App\Modules\Billing\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An invoice of the platform to a company. Buyer, seller and tax are copies of that day. Paying it is what makes its lines happen.
 *
 * @property array{name: string, address: string|null, country: string|null, email: string|null, tax_number: string|null} $buyer
 * @property array{name: string, address: string|null, tax_number: string|null, bank: string|null} $seller
 * @property Carbon $issued_at
 * @property Carbon $due_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $voided_at
 * @property Carbon|null $next_attempt_at
 */
class PlatformInvoice extends Model
{
    use BelongsToTenant, HasPublicId;

    public const KINDS = ['renewal' => 'Renewal', 'order' => 'Order', 'change' => 'Change of plan', 'usage' => 'Pay per use', 'typed' => 'Other'];

    protected $guarded = [];

    protected $casts = ['buyer' => 'array', 'seller' => 'array', 'net' => 'decimal:4', 'tax' => 'decimal:4', 'total' => 'decimal:4', 'paid' => 'decimal:4', 'refunded' => 'decimal:4', 'tax_rate' => 'decimal:4',
        'issued_at' => 'datetime', 'due_at' => 'datetime', 'paid_at' => 'datetime', 'voided_at' => 'datetime', 'next_attempt_at' => 'datetime'];

    /** @return HasMany<PlatformInvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PlatformInvoiceLine::class, 'invoice_id')->orderBy('position');
    }

    /** @return HasMany<PlatformPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(PlatformPayment::class, 'invoice_id')->orderBy('id');
    }

    /** @return HasMany<PlatformRefund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(PlatformRefund::class, 'invoice_id')->orderBy('id');
    }

    /** @return HasMany<PaymentAttempt, $this> */
    public function attemptLog(): HasMany
    {
        return $this->hasMany(PaymentAttempt::class, 'invoice_id')->orderBy('number');
    }

    public function money(string $column = 'amount'): Money
    {
        return Money::of((string) $this->getAttribute($column), (string) $this->currency);
    }

    public function due(): Money
    {
        return $this->money('total')->minus($this->money('paid'));
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function isOverdue(): bool
    {
        return $this->isOpen() && $this->due_at->isPast();
    }

    /** @return array{0: string, 1: string} label and tone */
    public function state(): array
    {
        return match (true) {
            $this->isOverdue() => ['Overdue', 'bad'],
            $this->isOpen() => [bccomp($this->paid, '0', 4) > 0 ? 'Partly paid' : 'Open', 'warn'],
            $this->status === 'void' => ['Void', 'mute'],
            bccomp($this->refunded, '0', 4) > 0 => [bccomp($this->refunded, $this->total, 4) >= 0 ? 'Refunded' : 'Partly refunded', 'info'],
            default => ['Paid', 'good'],
        };
    }
}
