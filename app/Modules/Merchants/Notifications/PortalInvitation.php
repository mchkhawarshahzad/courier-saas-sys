<?php

namespace App\Modules\Merchants\Notifications;

use App\Core\Mail\CompanyMail;
use App\Modules\Identity\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/** Confirms the address of someone who applied, or invites a colleague. Either way the link sets the password. */
class PortalInvitation extends CompanyMail
{
    public function __construct(private readonly string $token, private readonly bool $applied) {}

    public function toMail(User $user): MailMessage
    {
        $company = $user->tenant->name;

        return $this->message()
            ->subject($this->applied ? __('Confirm your email address') : __('Your sign-in for :name', ['name' => $company]))
            ->greeting(__('Hello :name,', ['name' => $user->name]))
            ->line($this->applied
                ? __('Thank you for applying for a merchant account with :name. Choose a password to confirm this address and complete your application.', ['name' => $company])
                : __('You can now use the merchant portal of :name. Choose a password to sign in.', ['name' => $company]))
            ->action(__('Choose a password'), $user->tenant->url("/merchant/set-password/{$this->token}"))
            ->line(__('The link works once and expires in :hours hours.', ['hours' => config('platform.invite_expires_hours')]));
    }
}
