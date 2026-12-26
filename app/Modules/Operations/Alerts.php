<?php

namespace App\Modules\Operations;

use App\Modules\Operations\Notifications\SystemAlert;
use App\Modules\Platform\Models\PlatformAdmin;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/** Tells the admins of the platform that something needs them, and not again for the same thing within some hours. */
class Alerts
{
    /** @param  list<string>  $lines */
    public function send(string $about, string $title, array $lines, int $quietHours = 12): void
    {
        if (Cache::add("alert:{$about}", true, now()->addHours($quietHours))) {
            Notification::send(PlatformAdmin::query()->where('is_active', true)->get(), new SystemAlert($title, $lines));
        }
    }

    public function solved(string $about): void
    {
        Cache::forget("alert:{$about}");
    }
}
