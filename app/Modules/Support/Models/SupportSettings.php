<?php

namespace App\Modules\Support\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** @property array<string, array{0: string, 1: string}|null>|null $working_hours */
class SupportSettings extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = ['working_hours' => 'array', 'liability' => 'decimal:4'];

    public static function current(): self
    {
        return self::query()->first() ?? self::query()->createOrFirst([]);
    }
}
