<?php

namespace App\Modules\Platform\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\Files\StoredFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** @property Carbon $created_at */
class PlatformTicketMessage extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $casts = ['is_platform' => 'boolean', 'is_internal' => 'boolean'];

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class);
    }
}
