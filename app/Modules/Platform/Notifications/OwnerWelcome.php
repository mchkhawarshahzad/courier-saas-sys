<?php

namespace App\Modules\Platform\Notifications;

use App\Core\Mail\QueuedMail;
use App\Core\Settings\PlatformSettings;
use App\Modules\Identity\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

class OwnerWelcome extends QueuedMail
{
    public function __construct(private readonly string $token) {}

    public function toMail(User $user): MailMessage
    {
        $tenant = $user->tenant;

        return $this->message()
            ->subject("{$tenant->name} is ready")
            ->greeting("Welcome, {$user->name}")
            ->line('Your company account on '.app(PlatformSettings::class)->get('platform_name').' is approved. Choose a password to sign in and finish the setup.')
            ->action('Choose a password', $tenant->url("/app/set-password/{$this->token}"))
            ->line("From then on, your team signs in at {$tenant->url('/app')}.")
            ->line('The link works once and expires in '.config('platform.invite_expires_hours').' hours. After that, use "Forgot password" on the sign-in page.');
    }
}
