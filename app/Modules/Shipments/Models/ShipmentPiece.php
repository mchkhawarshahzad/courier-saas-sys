<?php

namespace App\Modules\Shipments\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ShipmentPiece extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['weight' => 'decimal:3', 'length' => 'decimal:2', 'width' => 'decimal:2', 'height' => 'decimal:2'];

    public function size(): ?string
    {
        return $this->length === null ? null : implode(' × ', array_map(fn ($v) => rtrim(rtrim((string) $v, '0'), '.'), [$this->length, $this->width, $this->height])).' cm';
    }
}
