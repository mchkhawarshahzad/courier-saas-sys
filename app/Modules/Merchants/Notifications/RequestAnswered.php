<?php

namespace App\Modules\Merchants\Notifications;

use App\Core\Mail\CompanyMail;
use App\Modules\Identity\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

class RequestAnswered extends CompanyMail
{
    public function __construct(private readonly string $kind, private readonly bool $accepted, private readonly ?string $reply) {}

    public function toMail(User $user): MailMessage
    {
        $kind = ['pickup' => __('pickup'), 'cancellation' => __('cancellation'), 'return' => __('return')][$this->kind];
        $mail = $this->message()
            ->subject($this->accepted ? __('Your request is accepted: :kind', ['kind' => $kind]) : __('Your request is declined: :kind', ['kind' => $kind]))
            ->greeting(__('Hello :name,', ['name' => $user->name]))
            ->line($this->accepted ? __('We accepted your request.') : __('We could not accept your request.'));

        if ($this->reply) {
            $mail->line($this->reply);
        }

        return $mail->action(__('See your requests'), $user->tenant->url('/merchant/requests'));
    }
}
