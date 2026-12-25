<?php

namespace App\Modules\Identity\Notifications;

use App\Core\Mail\QueuedMail;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\PlatformAdmin;
use Illuminate\Notifications\Messages\MailMessage;

class PasswordResetLink extends QueuedMail
{
    public function __construct(private readonly string $token) {}

    public function toMail(User|PlatformAdmin $account): MailMessage
    {
        $url = $account instanceof User
            ? $account->tenant->url("/app/set-password/{$this->token}")
            : route('platform.password.edit', $this->token);

        return $this->message()
            ->subject('Reset your password')
            ->greeting("Hello {$account->name},")
            ->line('Use this link to choose a new password.')
            ->action('Reset password', $url)
            ->line('The link works once and expires in '.config('platform.reset_expires_minutes').' minutes. If you did not ask for it, ignore this email; your password stays the same.');
    }
}
