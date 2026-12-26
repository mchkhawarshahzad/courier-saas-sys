<?php

namespace App\Modules\Website\Notifications;

use App\Core\Mail\CompanyMail;
use App\Modules\Identity\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

class CustomerWelcome extends CompanyMail
{
    public function __construct(private readonly string $token) {}

    public function toMail(User $user): MailMessage
    {
        return $this->message()
            ->subject(__('Confirm your email address'))
            ->greeting(__('Hello :name,', ['name' => $user->name]))
            ->line(__('Choose a password to open your account with :name.', ['name' => $user->tenant->name]))
            ->action(__('Choose a password'), $user->tenant->url("/account/set-password/{$this->token}"))
            ->line(__('The link works once and expires in :hours hours.', ['hours' => config('platform.invite_expires_hours')]).' '.__('If you did not ask for it, ignore this email.'));
    }
}
