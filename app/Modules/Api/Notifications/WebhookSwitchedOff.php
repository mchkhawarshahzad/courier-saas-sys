<?php

namespace App\Modules\Api\Notifications;

use App\Core\Mail\CompanyMail;
use App\Modules\Identity\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

class WebhookSwitchedOff extends CompanyMail
{
    public function __construct(private readonly string $url) {}

    public function toMail(User $user): MailMessage
    {
        return $this->message()->subject(__('A webhook was switched off'))->greeting(__('Hello :name,', ['name' => $user->name]))
            ->line(__('Your address :url has not answered for three days, so we stopped calling it.', ['url' => $this->url]))
            ->line(__('Correct it and switch it on again. Events of the last 30 days can be sent once more from the list.'))
            ->action(__('Open the API page'), $user->tenant->url('/merchant/api'));
    }
}
