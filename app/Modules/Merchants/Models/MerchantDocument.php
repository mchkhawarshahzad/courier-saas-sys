<?php

namespace App\Modules\Merchants\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\Files\StoredFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MerchantDocument extends Model
{
    use BelongsToTenant, HasPublicId;

    public const TYPES = ['registration' => 'Business registration', 'tax' => 'Tax certificate', 'identity' => 'Identity document of the owner', 'address' => 'Proof of address', 'other' => 'Other document'];

    /** status => [label, tone] */
    public const STATES = ['waiting' => ['Waiting for review', 'warn'], 'accepted' => ['Accepted', 'good'], 'rejected' => ['Not accepted', 'bad']];

    protected $guarded = [];

    protected $attributes = ['status' => 'waiting'];

    protected $casts = ['reviewed_at' => 'datetime'];

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'stored_file_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
