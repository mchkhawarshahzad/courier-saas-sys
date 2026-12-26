<?php

namespace App\Modules\Identity\Notifications;

use App\Core\Mail\QueuedMail;
use App\Modules\Identity\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

class StaffInvitation extends QueuedMail
{
    public function __construct(private readonly string $token) {}

    public function toMail(User $user): MailMessage
    {
        $company = $user->tenant->name;

        return $this->message()
            ->subject("Join {$company}")
            ->greeting("Hello {$user->name},")
            ->line("{$company} has created an account for you. Choose a password to sign in.")
            ->action('Choose a password', $user->tenant->url("/app/set-password/{$this->token}"))
            ->line('The link works once and expires in '.config('platform.invite_expires_hours').' hours.');
    }
}
