<?php

namespace App\Modules\Platform\Notifications;

use App\Core\Mail\QueuedMail;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Str;

class PlatformTicketNotice extends QueuedMail
{
    public function __construct(private readonly string $number, private readonly string $subject, private readonly string $body, private readonly string $url, public readonly bool $toPlatform) {}

    public function toMail(object $to): MailMessage
    {
        return $this->message()->subject("{$this->number}: {$this->subject}")
            ->line($this->toPlatform ? 'A company has written to you:' : 'We have answered your question:')
            ->line(Str::limit($this->body, 600))->action($this->toPlatform ? 'Answer' : 'Read and reply', $this->url);
    }
}
