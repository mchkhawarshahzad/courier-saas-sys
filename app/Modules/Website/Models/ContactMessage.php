<?php

namespace App\Modules\Website\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactMessage extends Model
{
    use BelongsToTenant, HasPublicId;

    public const TOPICS = ['shipment' => 'A shipment', 'price' => 'Prices and services', 'business' => 'Shipping for my business', 'complaint' => 'A complaint', 'other' => 'Something else'];

    protected $guarded = [];

    protected $casts = ['handled_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }
}
