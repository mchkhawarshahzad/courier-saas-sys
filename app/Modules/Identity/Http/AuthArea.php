<?php

namespace App\Modules\Identity\Http;

use App\Core\Settings\PlatformSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/** Lets one set of sign-in screens serve the platform panel and every company's panel. */
class AuthArea
{
    public function __construct(private readonly TenantContext $context, private readonly PlatformSettings $settings) {}

    public function isPlatform(): bool
    {
        return $this->context->isPlatform();
    }

    public function guard(): StatefulGuard
    {
        /** @var StatefulGuard */
        return Auth::guard($this->isPlatform() ? 'platform' : 'web');
    }

    /** @return Builder<PlatformAdmin>|Builder<User> */
    public function accounts(): Builder
    {
        return $this->isPlatform() ? PlatformAdmin::query() : User::query()->staff();
    }

    /** @return array<string, mixed> conditions every sign-in must meet besides the password */
    public function conditions(): array
    {
        return $this->isPlatform() ? ['is_active' => true] : ['is_active' => true, 'type' => 'staff'];
    }

    public function route(string $name, mixed $parameters = []): string
    {
        return route(($this->isPlatform() ? 'platform.' : 'tenant.').$name, $parameters);
    }

    public function name(): string
    {
        return $this->isPlatform() ? $this->settings->get('platform_name') : $this->context->tenantOrFail()->name;
    }

    /** Keeps attempts against one company from locking accounts of another. */
    public function throttleKey(string $email, ?string $ip): string
    {
        return 'login:'.($this->context->id() ?? 'platform').':'.sha1(mb_strtolower($email).'|'.$ip);
    }
}
