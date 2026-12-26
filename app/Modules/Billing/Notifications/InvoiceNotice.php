<?php

namespace App\Modules\Billing\Notifications;

use App\Core\Mail\QueuedMail;
use App\Modules\Identity\Models\User;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;

class InvoiceNotice extends QueuedMail
{
    /** @param  'invoice'|'paid'|'overdue'|'declined'|'refunded'  $what */
    public function __construct(
        public readonly string $what,
        private readonly string $company,
        public readonly string $number,
        private readonly string $amount,
        private readonly string $due,
        private readonly string $url,
        private readonly ?string $detail = null,
    ) {}

    public function toMail(User|AnonymousNotifiable $to): MailMessage
    {
        [$subject, $text, $button] = match ($this->what) {
            'invoice' => ["{$this->company}: invoice {$this->number}", "Invoice {$this->number} of {$this->amount} is due on {$this->due}.", 'View and pay'],
            'paid' => ["{$this->company}: thank you for your payment", "Invoice {$this->number} is paid.", 'View invoice'],
            'overdue' => ["{$this->company}: invoice {$this->number} is overdue", "Invoice {$this->number} of {$this->amount} was due on {$this->due}. Please pay it, so that everything keeps working.", 'View and pay'],
            'declined' => ["{$this->company}: your card was not accepted", "We could not charge your card for invoice {$this->number} of {$this->amount}. ".($this->detail ?? '').' You can pay with another card or by bank transfer.', 'View and pay'],
            'refunded' => ["{$this->company}: refund for invoice {$this->number}", "We have refunded {$this->detail}. It can take some days until you see it.", 'View invoice'],
        };

        return $this->message()->subject($subject)->greeting($to instanceof User ? "Hello {$to->name}," : 'Hello,')->line($text)->action($button, $this->url);
    }
}
