<?php

namespace App\Modules\Merchants\Notifications;

use App\Core\Mail\CompanyMail;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Enums\MerchantStatus;
use Illuminate\Notifications\Messages\MailMessage;

class MerchantDecision extends CompanyMail
{
    public function __construct(private readonly MerchantStatus $status, private readonly ?string $reason) {}

    public function toMail(User $user): MailMessage
    {
        $approved = $this->status === MerchantStatus::Active;
        $mail = $this->message()
            ->subject($approved ? __('Your merchant account is open') : __('Your merchant account'))
            ->greeting(__('Hello :name,', ['name' => $user->name]))
            ->line(match ($this->status) {
                MerchantStatus::Active => __('Your merchant account is approved. You can book shipments now.'),
                MerchantStatus::Suspended => __('Your merchant account is suspended. Shipments on their way continue, new ones cannot be booked.'),
                default => __('We could not approve your merchant account.'),
            });

        if ($this->reason) {
            $mail->line(__('Reason: :reason', ['reason' => $this->reason]));
        }

        return $mail->action(__('Open the merchant portal'), $user->tenant->url('/merchant'));
    }
}
