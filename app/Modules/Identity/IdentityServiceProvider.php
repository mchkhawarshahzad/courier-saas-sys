<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\RiderApp\Devices;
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

        // However it happened, a changed account is signed out on every phone.
        User::updated(function (User $user) {
            if ($user->type === UserType::Rider && $user->wasChanged(['password', 'email', 'is_active'])) {
                $this->app->make(Devices::class)->signOutAll($user);
            }
        });
    }
}
