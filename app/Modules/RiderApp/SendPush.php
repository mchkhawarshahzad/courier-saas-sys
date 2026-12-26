<?php

namespace App\Modules\RiderApp;

use App\Modules\RiderApp\Models\RiderDevice;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Several changes within a few seconds make one message. */
class SendPush implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $uniqueFor = 60;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(private readonly int $deviceId) {}

    public function uniqueId(): string
    {
        return (string) $this->deviceId;
    }

    public function handle(Fcm $fcm): void
    {
        $device = RiderDevice::query()->signedIn()->whereNotNull('push_token')->find($this->deviceId);

        if ($device === null) {
            return;
        }

        $locale = $device->locale ?? 'en';

        if (! $fcm->send((string) $device->push_token, __('Your work has changed', locale: $locale), __('Open the app to see it.', locale: $locale), ['type' => 'work'])) {
            // The app was removed from this phone, or it has a new address.
            RiderDevice::query()->whereKey($device->id)->where('push_token', $device->push_token)->update(['push_token' => null]);
        }
    }
}
