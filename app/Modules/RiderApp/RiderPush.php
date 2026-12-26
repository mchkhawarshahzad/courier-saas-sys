<?php

namespace App\Modules\RiderApp;

use App\Modules\RiderApp\Models\RiderDevice;

/** Tells phones that the work has changed. It says nothing about parcels or people; the app asks for the work itself. */
class RiderPush
{
    public function __construct(private readonly Fcm $fcm) {}

    /** @param  list<int>  $users */
    public function changed(array $users): void
    {
        if (! $this->fcm->isSetUp()) {
            return;
        }

        foreach (RiderDevice::query()->signedIn()->whereIn('user_id', $users)->whereNotNull('push_token')->pluck('id') as $id) {
            SendPush::dispatch($id)->afterCommit()->delay(now()->addSeconds(5));
        }
    }
}
