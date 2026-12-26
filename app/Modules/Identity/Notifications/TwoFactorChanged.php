<?php

namespace App\Modules\Identity\Notifications;

use App\Core\Mail\QueuedMail;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\PlatformAdmin;
use Illuminate\Notifications\Messages\MailMessage;

/** Somebody who took over an account would do this first, so the owner of the address hears of it. */
class TwoFactorChanged extends QueuedMail
{
    /** @param  'on'|'off'|'reset'|'recovery'  $what */
    public function __construct(private readonly string $what) {}

    public function toMail(User|PlatformAdmin $account): MailMessage
    {
        $own = $account instanceof PlatformAdmin || $account->type === UserType::Staff;

        return ($own ? $this->message() : $this->companyMessage())
            ->subject(__('Your sign-in has changed'))
            ->greeting(__('Hello :name,', ['name' => $account->name]))
            ->line(match ($this->what) {
                'on' => __('Two-factor sign-in is now on. From now on you also enter a code of your authenticator app.'),
                'off' => __('Two-factor sign-in is now off. Your password alone opens your account.'),
                'reset' => __('Two-factor sign-in was switched off for you, because you asked for it or lost your phone. Set it up again when you sign in.'),
                'recovery' => __('Somebody signed in with one of your recovery codes.'),
            })
            ->line(__('If that was not you, change your password now and tell us.'));
    }
}
