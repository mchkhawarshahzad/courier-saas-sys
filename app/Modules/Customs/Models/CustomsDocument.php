<?php

namespace App\Modules\Customs\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\Files\StoredFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A paper that customs asks for, such as a certificate of origin. */
class CustomsDocument extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'stored_file_id');
    }
}
