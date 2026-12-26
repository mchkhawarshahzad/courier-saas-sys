<?php

namespace App\Core\Mail;

use Illuminate\Notifications\Messages\MailMessage;

/** Email in the name of a courier company. */
abstract class CompanyMail extends QueuedMail
{
    protected function message(): MailMessage
    {
        return $this->companyMessage();
    }
}
