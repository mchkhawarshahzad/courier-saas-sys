<?php

namespace App\Modules\Dispatch\Notifications;

use App\Core\Mail\CompanyMail;
use Illuminate\Notifications\Messages\MailMessage;

class DeliveryCodeMail extends CompanyMail
{
    public function __construct(private readonly string $code, private readonly string $number, private readonly string $receiver, private readonly string $company) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->message()
            ->subject(__('Delivery code for :number', ['number' => $this->number]))
            ->greeting(__('Hello :name,', ['name' => $this->receiver]))
            ->line(__('Your parcel :number from :name is out for delivery today.', ['number' => $this->number, 'name' => $this->company]))
            ->line(__('Give this code to the rider only when you have the parcel in your hands:'))
            ->line("**{$this->code}**")
            ->line(__('Nobody from :name will ask you for this code by phone or message.', ['name' => $this->company]));
    }
}
