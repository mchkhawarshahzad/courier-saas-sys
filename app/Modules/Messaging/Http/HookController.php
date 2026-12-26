<?php

namespace App\Modules\Messaging\Http;

use App\Modules\Messaging\Channels;
use App\Modules\Messaging\Channels\SmsChannel;
use App\Modules\Messaging\Models\Message;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** What providers and receivers tell us about messages. None of them has a session. */
class HookController
{
    public function __construct(private readonly Channels $channels, private readonly TenantContext $context) {}

    public function twilio(Request $request, string $message): Response
    {
        $token = (string) ($this->channels->own('sms')?->settings['token'] ?? '');
        $url = $this->context->tenantOrFail()->url("/hooks/twilio/{$message}");
        abort_unless($token !== '' && hash_equals(SmsChannel::signature($url, $request->post(), $token), (string) $request->header('X-Twilio-Signature')), 403);
        $row = Message::query()->where('ulid', $message)->where('channel', 'sms')->where('provider_id', $request->input('MessageSid'))->first();

        match ($request->input('MessageStatus')) {
            'delivered' => $row?->update(['state' => 'delivered', 'delivered_at' => now()]),
            'undelivered', 'failed' => $row?->update(['state' => 'failed', 'error' => 'Twilio '.mb_substr((string) $request->input('ErrorCode'), 0, 20).': not delivered']),
            default => null,
        };

        return response()->noContent();
    }

    /** Meta asks once whether this address is ours. */
    public function verifyWhatsApp(Request $request): Response
    {
        $verify = (string) ($this->channels->own('whatsapp')?->settings['verify'] ?? '');
        abort_unless($verify !== '' && $request->query('hub_mode') === 'subscribe' && hash_equals($verify, (string) $request->query('hub_verify_token')), 403);

        return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
    }

    public function whatsApp(Request $request): Response
    {
        $secret = (string) ($this->channels->own('whatsapp')?->settings['secret'] ?? '');
        abort_unless($secret !== '' && hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), (string) $request->header('X-Hub-Signature-256')), 403);

        foreach ((array) $request->json('entry') as $entry) {
            foreach ((array) data_get($entry, 'changes.*.value.statuses.*') as $status) {
                $row = Message::query()->where('channel', 'whatsapp')->where('provider_id', $status['id'] ?? '')->first();

                match ($status['status'] ?? null) {
                    'delivered', 'read' => $row?->update(['state' => 'delivered', 'delivered_at' => $row->delivered_at ?? now()]),
                    'failed' => $row?->update(['state' => 'failed', 'error' => mb_substr('WhatsApp '.data_get($status, 'errors.0.code').': '.data_get($status, 'errors.0.title'), 0, 480)]),
                    default => null,
                };
            }
        }

        return response()->noContent();
    }

    /** Opening the link changes nothing: mail programs open links by themselves. */
    public function stopPage(string $message): View
    {
        return view('site.stop', ['message' => $this->stoppable($message)]);
    }

    public function stop(string $message): RedirectResponse
    {
        $m = $this->stoppable($message);
        DB::table('message_optouts')->insertOrIgnore(['tenant_id' => $this->context->idOrFail(), 'channel' => $m->channel, 'address' => $m->recipient, 'created_at' => now()]);

        return redirect()->to("/messages/{$m->ulid}/stop?done=1");
    }

    private function stoppable(string $ulid): Message
    {
        return Message::query()->where('ulid', $ulid)->whereNull('user_id')->where('channel', 'email')->firstOrFail();
    }
}
