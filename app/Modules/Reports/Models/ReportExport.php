<?php

namespace App\Modules\Reports\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\Files\StoredFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * @property array<string, string> $filters
 * @property Carbon|null $expires_at
 */
class ReportExport extends Model
{
    use BelongsToTenant, HasPublicId;

    public const FORMATS = ['csv' => 'CSV', 'xlsx' => 'Excel', 'pdf' => 'PDF'];

    protected $guarded = [];

    protected $casts = ['filters' => 'array', 'expires_at' => 'datetime'];

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'stored_file_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** An export holds what its owner may see, so only the owner can open it. */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query, $value, $field)->where('user_id', Auth::guard('web')->id());
    }
}
