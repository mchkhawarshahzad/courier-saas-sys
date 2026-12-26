<?php

namespace App\Modules\Dispatch\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class DeliverySettings extends Model
{
    use BelongsToTenant;

    public const DEFAULTS = ['needs_signature' => false, 'needs_photo' => false, 'needs_code' => false, 'needs_position' => false, 'max_attempts' => 3, 'max_stops' => 60, 'speed_kmh' => 25, 'stop_minutes' => 6, 'starts_at' => '09:00'];

    public const PROOFS = ['signature', 'photo', 'code', 'position'];

    protected $table = 'delivery_settings';

    protected $guarded = [];

    protected $casts = ['needs_signature' => 'boolean', 'needs_photo' => 'boolean', 'needs_code' => 'boolean', 'needs_position' => 'boolean'];

    public static function current(): self
    {
        return self::query()->first() ?? self::query()->createOrFirst([], self::DEFAULTS);
    }

    /** @return list<string> signature, photo, code, position */
    public function required(): array
    {
        return array_values(array_filter(self::PROOFS, fn ($proof) => $this->getAttribute("needs_{$proof}")));
    }
}
