<?php

namespace App\Modules\Operations\Notifications;

use App\Core\Mail\QueuedMail;
use App\Modules\Platform\Models\PlatformAdmin;
use Illuminate\Notifications\Messages\MailMessage;

class SystemAlert extends QueuedMail
{
    /** @param  list<string>  $lines */
    public function __construct(private readonly string $title, private readonly array $lines) {}

    public function toMail(PlatformAdmin $admin): MailMessage
    {
        $mail = $this->message()->error()->subject($this->title)->greeting($this->title);

        foreach ($this->lines as $line) {
            $mail->line($line);
        }

        return $mail->action('Open the system page', route('platform.system'));
    }
}
