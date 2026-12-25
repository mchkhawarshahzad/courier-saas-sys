<?php

namespace App\Modules\Riders\Notifications;

use App\Core\Mail\CompanyMail;
use App\Modules\Identity\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

class RiderInvitation extends CompanyMail
{
    public function __construct(private readonly string $token) {}

    public function toMail(User $user): MailMessage
    {
        $company = $user->tenant->name;

        return $this->message()
            ->subject(__('Your sign-in for :name', ['name' => $company]))
            ->greeting(__('Hello :name,', ['name' => $user->name]))
            ->line(__('You can now see your runs at :name on your phone. Choose a password to sign in.', ['name' => $company]))
            ->action(__('Choose a password'), $user->tenant->url("/rider/set-password/{$this->token}"))
            ->line(__('The link works once and expires in :hours hours.', ['hours' => config('platform.invite_expires_hours')]));
    }
}
