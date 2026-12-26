<?php

namespace App\Modules\Messaging\Channels;

use App\Core\Http\PublicAddress;
use App\Core\Http\UnreachableAddress;
use App\Modules\Messaging\MessageMail;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Sending;
use App\Tenancy\TenantContext;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/** Through the company's own mail server, or the platform's in the company's name. */
class EmailChannel implements Channel
{
    public const PORTS = [25, 465, 587, 2525];

    public function __construct(private readonly TenantContext $context) {}

    public function send(Message $message, array $settings): ?string
    {
        $mail = new MessageMail($message, $this->context->tenantOrFail(), $settings['from'] ?? (string) config('mail.from.address'));

        try {
            return ($settings === [] ? Mail::mailer() : $this->own($settings))->to($message->recipient)->sendNow($mail)?->getMessageId();
        } catch (UnreachableAddress $e) {
            throw Sending::later($e->getMessage());
        } catch (RfcComplianceException) {
            throw Sending::never(__('This is not an email address.'));
        } catch (TransportExceptionInterface $e) {
            // A server that answers 5xx has decided; anything else may be over in a minute.
            throw preg_match('/\b5\d\d[ "]/', $e->getMessage()) ? Sending::never($e->getMessage()) : Sending::later($e->getMessage());
        }
    }

    /** @param  array<string, string|null>  $settings */
    private function own(array $settings): Mailer
    {
        $host = (string) $settings['host'];
        $port = (int) $settings['port'];
        $transport = new EsmtpTransport(PublicAddress::of($host), $port, $port === 465);
        $stream = $transport->getStream();

        if ($stream instanceof SocketStream) {
            // Connected to the address that was checked, with a certificate for the name.
            $stream->setTimeout(15)->setStreamOptions(['ssl' => ['peer_name' => $host]]);
        }

        if (filled($settings['username'] ?? null)) {
            $transport->setUsername((string) $settings['username'])->setPassword((string) $settings['password']);
            $transport->setRequireTls(! config('services.outbound.allow_private') && $port !== 465);
        }

        return new Mailer('company', app('view'), $transport, app('events'));
    }
}
