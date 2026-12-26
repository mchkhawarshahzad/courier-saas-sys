<?php

namespace App\Modules\Platform\Notifications;

use App\Core\Mail\QueuedMail;
use App\Modules\Identity\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

class CompanyStatusChanged extends QueuedMail
{
    public function __construct(private readonly string $change, private readonly ?string $reason) {}

    public function toMail(User $user): MailMessage
    {
        $name = $user->tenant->name;
        $text = match ($this->change) {
            'rejected' => 'We could not approve your sign-up.',
            'suspended' => 'Your company account is suspended. Nobody can sign in until it is reactivated. Your data is kept.',
            'terminated' => 'Your company account is closed. Contact us if you need a copy of your data.',
            default => 'Your company account is active again. Your team can sign in as before.',
        };

        $mail = $this->message()->subject("{$name}: account {$this->change}")->greeting("Hello {$user->name},")->line($text);

        return $this->reason ? $mail->line("Reason: {$this->reason}") : $mail;
    }
}
