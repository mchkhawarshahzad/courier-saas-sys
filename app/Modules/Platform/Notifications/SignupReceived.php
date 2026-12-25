<?php

namespace App\Modules\Platform\Notifications;

use App\Core\Mail\QueuedMail;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Tenancy\Models\Tenant;
use Illuminate\Notifications\Messages\MailMessage;

/** Sent to the applicant and to every active platform admin. */
class SignupReceived extends QueuedMail
{
    public function __construct(private readonly Tenant $tenant) {}

    public function toMail(User|PlatformAdmin $to): MailMessage
    {
        if ($to instanceof PlatformAdmin) {
            return $this->message()
                ->subject("New sign-up: {$this->tenant->name}")
                ->line("{$this->tenant->name} ({$this->tenant->email}) is waiting for approval.")
                ->action('Review', route('platform.tenants.show', $this->tenant));
        }

        return $this->message()
            ->subject('We received your sign-up')
            ->greeting("Hello {$to->name},")
            ->line("Thank you for signing up {$this->tenant->name}. We are reviewing the details.")
            ->line('When the account is approved you will get an email with a link to choose your password.');
    }
}
