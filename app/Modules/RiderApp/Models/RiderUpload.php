<?php

namespace App\Modules\RiderApp\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A signature or photo that arrived before the delivery it belongs to. */
class RiderUpload extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = ['used_at' => 'datetime'];

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class);
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
