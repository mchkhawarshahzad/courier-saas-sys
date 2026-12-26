<?php

namespace App\Modules\Shipments\Models;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\Models\Branch;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShipmentPiece extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['weight' => 'decimal:3', 'length' => 'decimal:2', 'width' => 'decimal:2', 'height' => 'decimal:2'];

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function isAt(Branch $branch): bool
    {
        return $this->holder_type === 'branch' && (int) $this->holder_id === $branch->id;
    }

    /** A code read by a scanner: the barcode of a piece, or the tracking number of a single one. */
    public static function scan(string $code): self
    {
        $code = strtoupper(trim($code));
        $piece = self::query()->with('shipment')->where('barcode', $code)->first();

        if ($piece) {
            return $piece;
        }

        $several = self::query()->whereHas('shipment', fn ($q) => $q->where('tracking_no', $code))->count();

        throw new DomainRuleViolation($several > 0
            ? __(':code has :count pieces. Scan the label of each piece.', ['code' => $code, 'count' => $several])
            : __('No parcel has the code :code.', ['code' => mb_substr($code, 0, 40)]));
    }

    public function size(): ?string
    {
        return $this->length === null ? null : implode(' × ', array_map(fn ($v) => rtrim(rtrim((string) $v, '0'), '.'), [$this->length, $this->width, $this->height])).' cm';
    }
}
