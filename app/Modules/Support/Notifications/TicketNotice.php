<?php

namespace App\Modules\Support\Notifications;

use App\Core\Mail\CompanyMail;
use App\Modules\Identity\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/** For staff, in English like their panel. */
class TicketNotice extends CompanyMail
{
    public function __construct(private readonly string $ticket, private readonly string $title, private readonly string $subject, private readonly string $body) {}

    public function toMail(User $user): MailMessage
    {
        return $this->message()->subject($this->title)->greeting("Hello {$user->name},")->line($this->title)->line("\"{$this->subject}\"")->line($this->body)->action('Open the ticket', $user->tenant->url("/app/support/{$this->ticket}"));
    }
}
