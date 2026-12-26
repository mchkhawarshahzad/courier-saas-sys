<?php

namespace App\Modules\Messaging;

use App\Modules\Messaging\Models\Message;
use App\Tenancy\Models\Tenant;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

class MessageMail extends Mailable
{
    private readonly ?string $stop;

    public function __construct(public readonly Message $message, private readonly Tenant $company, private readonly string $sender)
    {
        $this->locale($message->locale);
        // People with an account choose there; the code is not optional.
        $this->stop = $message->user_id === null && $message->event !== 'delivery.code' && $message->exists ? $company->url("/messages/{$message->ulid}/stop") : null;
    }

    public function envelope(): Envelope
    {
        return new Envelope(from: new Address($this->sender, $this->company->name), replyTo: [new Address($this->company->email, $this->company->name)], subject: (string) $this->message->subject);
    }

    public function headers(): Headers
    {
        return new Headers(text: $this->stop ? ['List-Unsubscribe' => "<{$this->stop}>", 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'] : []);
    }

    public function content(): Content
    {
        $url = $this->message->url ? $this->company->url($this->message->url) : null;
        // The button says where to go, so the address itself is left out of the text.
        $text = $url ? preg_replace('/\s*[^.!?۔]*'.preg_quote($url, '/').'/u', '', $this->message->body) : $this->message->body;

        return new Content(markdown: 'mail.message', with: ['text' => $text, 'url' => $url, 'company' => $this->company, 'stop' => $this->stop]);
    }
}
