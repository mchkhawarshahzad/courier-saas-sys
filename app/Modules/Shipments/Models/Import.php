<?php

namespace App\Modules\Shipments\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Address;
use App\Modules\Merchants\Models\Merchant;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\Files\StoredFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

class Import extends Model
{
    use BelongsToTenant, HasPublicId;

    /** status => [label, tone] */
    public const STATES = [
        'reading' => ['Reading the file', 'info'], 'checking' => ['Checking rows', 'info'], 'ready' => ['Ready to book', 'warn'], 'booking' => ['Booking', 'info'],
        'done' => ['Finished', 'good'], 'stopped' => ['Stopped', 'bad'], 'failed' => ['Failed', 'bad'], 'discarded' => ['Discarded', 'mute'],
    ];

    protected $guarded = [];

    protected $casts = ['finished_at' => 'datetime'];

    /** @return HasMany<ImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class)->orderBy('row_no');
    }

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

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function origin(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'origin_branch_id');
    }

    /** @return BelongsTo<Address, $this> */
    public function address(): BelongsTo
    {
        return $this->belongsTo(Address::class);
    }

    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->type !== UserType::Staff && $user->type !== UserType::Support) {
            $query->where('imports.from_portal', true)->where('imports.merchant_id', $user->merchant_id ?? 0);

            return;
        }

        $ids = app(BranchAccess::class)->ids($user);
        $query->when($ids !== null, fn ($q) => $q->whereIn('imports.origin_branch_id', $ids));
    }

    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        $user = Auth::guard('web')->user();
        $query = parent::resolveRouteBindingQuery($query, $value, $field);

        if ($user instanceof User) {
            $this->scopeVisibleTo($query, $user);

            return $query;
        }

        return $query->whereRaw('0 = 1');
    }

    public function isWorking(): bool
    {
        return in_array($this->status, ['reading', 'checking', 'booking'], true);
    }
}
