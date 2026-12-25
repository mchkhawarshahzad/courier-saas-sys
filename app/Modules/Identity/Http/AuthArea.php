<?php

namespace App\Modules\Identity\Http;

use App\Core\Settings\PlatformSettings;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Lets one set of sign-in screens serve the platform panel and the three areas
 * of a company's host: staff, merchants and customers. The route decides.
 */
class AuthArea
{
    public const ROUTES = ['staff' => 'tenant.', 'support' => 'tenant.', 'merchant' => 'tenant.portal.', 'customer' => 'tenant.account.'];

    public function __construct(private readonly TenantContext $context, private readonly PlatformSettings $settings) {}

    public function isPlatform(): bool
    {
        return $this->context->isPlatform();
    }

    public function type(): UserType
    {
        return match (true) {
            request()->routeIs('tenant.portal.*') => UserType::Merchant,
            request()->routeIs('tenant.account.*') => UserType::Customer,
            default => UserType::Staff,
        };
    }

    /** Merchants and customers: they see the company's website, in its languages. */
    public function isPublic(): bool
    {
        return ! $this->isPlatform() && $this->type() !== UserType::Staff;
    }

    public function layout(): string
    {
        return ! $this->isPlatform() && $this->type() === UserType::Customer ? 'layouts.account' : 'layouts.panel';
    }

    public function guard(): StatefulGuard
    {
        /** @var StatefulGuard */
        return Auth::guard($this->isPlatform() ? 'platform' : 'web');
    }

    /** @return Builder<PlatformAdmin>|Builder<User> */
    public function accounts(): Builder
    {
        return $this->isPlatform() ? PlatformAdmin::query() : User::query()->where('type', $this->type());
    }

    /** @return array<string, mixed> conditions every sign-in must meet besides the password */
    public function conditions(): array
    {
        return $this->isPlatform() ? ['is_active' => true] : ['is_active' => true, 'type' => $this->type()->value];
    }

    public function route(string $name, mixed $parameters = []): string
    {
        return route(($this->isPlatform() ? 'platform.' : self::ROUTES[$this->type()->value]).$name, $parameters);
    }

    /** Where a signed-in person belongs. */
    public static function homeOf(User $user): string
    {
        return route(self::ROUTES[$user->type->value].'dashboard');
    }

    public function name(): string
    {
        return $this->isPlatform() ? $this->settings->get('platform_name') : $this->context->tenantOrFail()->name;
    }

    /** Keeps attempts against one company, or one area, from locking accounts of another. */
    public function throttleKey(string $email, ?string $ip): string
    {
        $area = $this->isPlatform() ? 'platform' : $this->type()->value;

        return 'login:'.($this->context->id() ?? 'platform').":{$area}:".sha1(mb_strtolower($email).'|'.$ip);
    }
}
