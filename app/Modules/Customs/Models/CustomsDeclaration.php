<?php

namespace App\Modules\Customs\Models;

use App\Core\Money\Money;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** @property Carbon $invoice_date */
class CustomsDeclaration extends Model
{
    use BelongsToTenant;

    /** Incoterms 2020 for any way of transport. */
    public const INCOTERMS = [
        'DAP' => 'Delivered at place: the receiver pays duties and taxes', 'DDP' => 'Delivered duty paid: the sender pays duties and taxes', 'DPU' => 'Delivered at place unloaded: the receiver pays duties and taxes',
        'EXW' => 'Ex works: the receiver pays for the way, duties and taxes', 'FCA' => 'Free carrier: the receiver pays duties and taxes',
        'CPT' => 'Carriage paid to: the receiver pays duties and taxes', 'CIP' => 'Carriage and insurance paid to: the receiver pays duties and taxes',
    ];

    public const REASONS = ['sale' => 'Sale', 'gift' => 'Gift', 'sample' => 'Sample without commercial value', 'return' => 'Return of goods', 'repair' => 'Repair', 'personal' => 'Personal belongings', 'documents' => 'Documents'];

    protected $guarded = [];

    protected $casts = ['invoice_date' => 'date'];

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return HasMany<CustomsItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CustomsItem::class)->orderBy('position');
    }

    public function total(): Money
    {
        return $this->items->reduce(fn (Money $sum, CustomsItem $i) => $sum->plus($i->value($this->currency)), Money::zero($this->currency));
    }

    public function weight(): string
    {
        return $this->items->reduce(fn (string $sum, CustomsItem $i) => bcadd($sum, $i->weight, 3), '0');
    }

    /** Who pays at the border. */
    public function payer(): string
    {
        return $this->incoterm === 'DDP' ? 'sender' : 'receiver';
    }
}
