<?php

namespace App\Modules\Platform\Notifications;

use App\Core\Mail\QueuedMail;
use App\Core\Settings\PlatformSettings;
use App\Modules\Platform\Models\PlatformAdmin;
use Illuminate\Notifications\Messages\MailMessage;

class AdminInvitation extends QueuedMail
{
    public function __construct(private readonly string $token) {}

    public function toMail(PlatformAdmin $admin): MailMessage
    {
        return $this->message()
            ->subject('You are now a platform admin')
            ->greeting("Hello {$admin->name},")
            ->line('You have been given super admin access to '.app(PlatformSettings::class)->get('platform_name').'.')
            ->action('Choose a password', route('platform.password.edit', $this->token))
            ->line('The link works once and expires in '.config('platform.invite_expires_hours').' hours.');
    }
}
