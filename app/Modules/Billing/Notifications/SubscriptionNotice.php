<?php

namespace App\Modules\Billing\Notifications;

use App\Core\Mail\QueuedMail;
use App\Modules\Identity\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

class SubscriptionNotice extends QueuedMail
{
    /** @param 'ending'|'grace'|'expired'|'cancelled' $kind */
    public function __construct(private readonly string $kind, private readonly string $date) {}

    public function toMail(User $user): MailMessage
    {
        $name = $user->tenant->name;
        [$subject, $text] = match ($this->kind) {
            'ending' => ["{$name}: subscription ends on {$this->date}", "The current period of your subscription ends on {$this->date}. Contact us to renew so work continues without a break."],
            'grace' => ["{$name}: subscription needs renewal", "The paid period has ended. Everything keeps working until {$this->date}. Renew before then to avoid losing access."],
            'expired' => ["{$name}: subscription expired", 'Your team can no longer work in the system. Your data is kept. Contact us to renew.'],
            'cancelled' => ["{$name}: subscription cancelled", 'The subscription has ended as requested. Your data is kept. Contact us if you want to return.'],
        };

        return $this->message()->subject($subject)->greeting("Hello {$user->name},")->line($text)
            ->action('View subscription', $user->tenant->url('/app/subscription'));
    }
}
