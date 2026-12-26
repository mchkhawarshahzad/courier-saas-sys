<?php

namespace App\Modules\Carriers\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Modules\Finance\Models\Expense;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerStatement;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\Files\StoredFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $invoiced_on
 * @property Carbon|null $posted_on
 */
class CarrierInvoice extends Model
{
    use BelongsToTenant, HasPublicId;

    public const STATES = ['open' => ['Being checked', 'warn'], 'posted' => ['Accepted', 'good'], 'discarded' => ['Discarded', 'mute']];

    protected $guarded = [];

    protected $attributes = ['state' => 'open', 'accepted' => '0.0000'];

    protected $casts = ['tax' => 'decimal:4', 'accepted' => 'decimal:4', 'invoiced_on' => 'date', 'posted_on' => 'date'];

    /** @return BelongsTo<CarrierAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(CarrierAccount::class);
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** @return BelongsTo<Expense, $this> */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    /** @return BelongsTo<PartnerStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(PartnerStatement::class, 'partner_statement_id');
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'stored_file_id');
    }

    /** @return HasMany<CarrierInvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(CarrierInvoiceLine::class, 'invoice_id')->orderBy('id');
    }

    public function money(string $column): Money
    {
        return Money::of($this->getAttribute($column), $this->currency);
    }
}
