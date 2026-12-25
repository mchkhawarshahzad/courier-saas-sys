<?php

namespace App\Modules\RiderApp;

use App\Core\Audit\AuditLogger;
use App\Modules\Identity\Models\User;
use App\Modules\RiderApp\Models\RiderDevice;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Phones that are signed in. The phone keeps its token in the keystore; here only the hash is stored. */
class Devices
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /**
     * @param  array{installation: string, name: string, platform: string, version: string}  $phone
     * @return array{0: RiderDevice, 1: string} the device and its token, which is shown this once
     */
    public function signIn(User $user, array $phone, string $locale): array
    {
        return DB::transaction(function () use ($user, $phone, $locale) {
            $token = Str::random(64);
            // One phone, one rider: whoever used it before is signed out on it.
            $this->end(RiderDevice::query()->where('installation', $phone['installation'])->where('user_id', '!=', $user->id)->signedIn()->pluck('id')->all());
            $device = RiderDevice::query()->updateOrCreate(['user_id' => $user->id, 'installation' => $phone['installation']], [
                'name' => $phone['name'], 'platform' => $phone['platform'], 'app_version' => $phone['version'], 'locale' => $locale,
                'token_hash' => $this->hash($token), 'push_token' => null, 'last_seen_at' => now(), 'signed_out_at' => null,
            ]);
            $user->forceFill(['last_login_at' => now()])->saveQuietly();
            $this->audit->record('rider_app.signed_in', "Signed in to the rider app on {$phone['name']}", $device, actor: $user);

            return [$device, $token];
        }, attempts: 3);
    }

    public function find(string $token): ?RiderDevice
    {
        return $token === '' ? null : RiderDevice::query()->with('user.roles.permissions')->where('token_hash', $this->hash($token))->signedIn()->first();
    }

    public function signOut(RiderDevice $device): void
    {
        DB::transaction(function () use ($device) {
            $this->end([$device->id]);
            $this->audit->record('rider_app.signed_out', "Signed the rider app out on {$device->name}", $device);
        });
    }

    /** After a new password, a new email address, or when the rider was deactivated. */
    public function signOutAll(User $user): void
    {
        $this->end(RiderDevice::query()->where('user_id', $user->id)->signedIn()->pluck('id')->all());
    }

    /** @param  list<int>  $ids */
    private function end(array $ids): void
    {
        RiderDevice::query()->whereKey($ids)->update(['signed_out_at' => now(), 'push_token' => null]);
    }

    private function hash(string $token): string
    {
        return hash('sha256', $this->context->idOrFail().':'.$token);
    }
}
