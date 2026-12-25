<?php

namespace App\Modules\Platform\Notifications;

use App\Core\Mail\QueuedMail;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\SupportAccessGrant;
use Illuminate\Notifications\Messages\MailMessage;

class SupportAccessRequested extends QueuedMail
{
    public function __construct(private readonly SupportAccessGrant $grant) {}

    public function toMail(User $user): MailMessage
    {
        return $this->message()
            ->subject('Support asks for access to '.$user->tenant->name)
            ->greeting("Hello {$user->name},")
            ->line("{$this->grant->admin->name} from platform support asks for {$this->grant->levelLabel()} for {$this->grant->requested_minutes} minutes.")
            ->line("Reason: {$this->grant->reason}")
            ->action('Review the request', $user->tenant->url('/app/support-access'))
            ->line('Nobody can enter your account unless you approve. You can end the session at any time.');
    }
}
