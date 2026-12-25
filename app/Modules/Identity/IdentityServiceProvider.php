<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class IdentityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Catalogue permissions work everywhere Laravel checks abilities: @can, can: middleware, authorize().
        Gate::before(fn ($user, string $ability) => $user instanceof User && PermissionCatalogue::has($ability)
            ? $user->hasPermission($ability)
            : null);
    }
}
