<?php

namespace App\Modules\RiderApp\Http;

use App\Modules\Identity\Enums\UserType;
use App\Modules\RiderApp\Devices;
use App\Modules\Riders\Models\Rider;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Checked on every request, so signing a phone out in the panel takes effect at once. */
class RiderDeviceAuth
{
    public function __construct(private readonly Devices $devices) {}

    public function handle(Request $request, Closure $next): Response
    {
        $device = $this->devices->find((string) $request->bearerToken());
        $user = $device?->user;
        $rider = $user?->is_active && $user->type === UserType::Rider ? Rider::query()->with(['branch', 'vehicle', 'duty'])->where('user_id', $user->id)->first() : null;

        if ($device === null || $rider === null) {
            return RiderApi::refuse(401, 'signed_out', __('Please sign in again.'));
        }

        if ($device->last_seen_at?->lt(now()->subMinute()) ?? true) {
            $device->newQuery()->whereKey($device->id)->update(['last_seen_at' => now(), 'app_version' => mb_substr((string) $request->header('X-App-Version', $device->app_version), 0, 20)]);
        }

        // For this request only: there is no session, and nothing is written to a cookie.
        Auth::guard('web')->setUser($user);
        $request->attributes->set('device', $device);
        $request->attributes->set('rider', $rider->setRelation('user', $user));

        return $next($request);
    }
}
