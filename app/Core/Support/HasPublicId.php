<?php

namespace App\Core\Support;

use Illuminate\Database\Eloquent\Concerns\HasUlids;

/** A numeric key inside, a ULID in every address. */
trait HasPublicId
{
    use HasUlids;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
