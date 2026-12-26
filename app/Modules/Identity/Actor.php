<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;

/** Who acts inside the current company. A platform administrator setting one up is nobody there. */
class Actor
{
    public static function current(): ?User
    {
        $user = Auth::guard('web')->user();

        return $user instanceof User && $user->tenant_id === app(TenantContext::class)->id() ? $user : null;
    }
}
