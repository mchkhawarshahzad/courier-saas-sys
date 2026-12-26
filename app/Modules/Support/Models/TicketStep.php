<?php

namespace App\Modules\Support\Models;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Who is told when a ticket is late. */
class TicketStep extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    public const ABOUT = ['answer' => 'the first answer', 'solve' => 'the solution'];

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
