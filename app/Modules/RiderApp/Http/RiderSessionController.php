<?php

namespace App\Modules\RiderApp\Http;

use App\Modules\Billing\Entitlements;
use App\Modules\Company\Brand;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\RiderApp\Devices;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

class RiderSessionController
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly TenantContext $context, private readonly Devices $devices) {}

    /** What the app shows before sign-in, so a rider sees that the address is the right one. */
    public function company(Brand $brand): JsonResponse
    {
        $tenant = $this->context->tenantOrFail();
        $shown = $brand->current();

        return response()->json(['name' => $tenant->name, 'logo' => $shown['logo'], 'color' => $shown['whiteLabel'] ? $tenant->brand_color : null, 'forgot_password' => $tenant->url('/rider/forgot-password')]);
    }

    public function store(Request $request, Entitlements $entitlements): JsonResponse|BaseResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:191'], 'password' => ['required', 'string', 'max:200'],
            'installation' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:120'], 'platform' => ['required', Rule::in(['android', 'ios'])], 'version' => ['required', 'string', 'max:20'],
        ]);
        // The same count as the sign-in page of riders, so the app gives nobody more tries.
        $key = 'login:'.$this->context->idOrFail().':'.UserType::Rider->value.':'.sha1(mb_strtolower($data['email']).'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages(['email' => __('Too many attempts. Try again in :seconds seconds.', ['seconds' => RateLimiter::availableIn($key)])]);
        }

        $user = User::query()->where('type', UserType::Rider)->where('email', $data['email'])->where('is_active', true)->first();
        // An unknown address takes as long as a wrong password.
        $right = Hash::check($data['password'], $user->password ?? self::nobody());

        if ($user === null || ! $right) {
            RateLimiter::hit($key);

            throw ValidationException::withMessages(['email' => __('The email or password is not correct.')]);
        }

        RateLimiter::clear($key);

        if (! $entitlements->allows($this->context->tenantOrFail(), 'mobile_app')) {
            return RiderApi::refuse(403, 'plan', __('The rider app is not part of this company\'s plan. Use the rider page in your browser.'));
        }

        [, $token] = $this->devices->signIn($user, $data, app()->getLocale());

        return response()->json(['token' => $token, 'rider' => ['id' => $user->ulid, 'name' => $user->name]], 201);
    }

    /** The address for push messages, and the language of the app. */
    public function update(Request $request): Response
    {
        $data = $request->validate(['push_token' => ['nullable', 'string', 'max:500']]);
        $request->attributes->get('device')->update(['push_token' => $data['push_token'] ?? null, 'locale' => app()->getLocale()]);
        $request->user()->forceFill(['locale' => app()->getLocale()])->saveQuietly();

        return response()->noContent();
    }

    public function destroy(Request $request): Response
    {
        $this->devices->signOut($request->attributes->get('device'));

        return response()->noContent();
    }

    private static function nobody(): string
    {
        static $hash;

        return $hash ??= Hash::make('nobody');
    }
}
