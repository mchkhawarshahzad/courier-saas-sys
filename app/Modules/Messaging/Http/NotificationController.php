<?php

namespace App\Modules\Messaging\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Http\PublicAddress;
use App\Modules\Messaging\Channels;
use App\Modules\Messaging\Channels\EmailChannel;
use App\Modules\Messaging\EventCatalogue;
use App\Modules\Messaging\MessageWriter;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageChannel;
use App\Modules\Messaging\Models\MessageText;
use App\Modules\Messaging\Phone;
use App\Modules\Messaging\Sending;
use App\Modules\Messaging\SendMessage;
use App\Modules\Website\Site;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** What a company tells people: when, how, in which words, and what became of it. */
class NotificationController
{
    public function __construct(private readonly AuditLogger $audit, private readonly Channels $channels, private readonly MessageWriter $writer) {}

    public function index(): View
    {
        return view('tenant.notifications.index', ['events' => EventCatalogue::all(), 'writer' => $this->writer, 'channels' => $this->channels, 'own' => MessageText::query()->get(['event', 'audience', 'channel'])->map(fn ($t) => "{$t->event}|{$t->audience}|{$t->channel}")->unique()->flip()]);
    }

    public function rules(Request $request, TenantContext $context): RedirectResponse
    {
        $on = $request->validate(['on' => ['nullable', 'array'], 'on.*' => ['string', 'max:80']])['on'] ?? [];
        $rows = [];

        foreach (EventCatalogue::all() as $event => $e) {
            foreach (array_keys($event === 'delivery.code' ? [] : $e['to']) as $audience) {
                foreach (self::channelsOf($audience) as $channel) {
                    $rows[] = ['tenant_id' => $context->idOrFail(), 'event' => $event, 'audience' => $audience, 'channel' => $channel, 'is_on' => in_array("{$event}|{$audience}|{$channel}", $on, true)];
                }
            }
        }

        DB::transaction(function () use ($rows) {
            DB::table('message_rules')->upsert($rows, ['tenant_id', 'event', 'audience', 'channel'], ['is_on']);
            $this->audit->record('notifications.rules', 'Changed which notifications are sent');
        });

        return back()->with('status', __('Saved.'));
    }

    /** @return list<string> strangers have no account to look into, and no browser we know */
    public static function channelsOf(string $audience): array
    {
        return in_array($audience, ['receiver', 'visitor'], true) ? ['email', 'sms', 'whatsapp'] : array_keys(EventCatalogue::CHANNELS);
    }

    public function text(string $event, string $audience, string $channel, Site $site): View
    {
        $this->known($event, $audience, $channel);

        return view('tenant.notifications.text', [
            'event' => $event, 'audience' => $audience, 'channel' => $channel, 'about' => EventCatalogue::all()[$event], 'locales' => $site->locales(), 'main' => $site->settings()->default_locale, 'writer' => $this->writer,
            'own' => MessageText::query()->where(compact('event', 'audience', 'channel'))->get()->keyBy('locale'),
        ]);
    }

    public function saveText(Request $request, string $event, string $audience, string $channel, Site $site): RedirectResponse
    {
        $this->known($event, $audience, $channel);
        $data = $request->validate([
            'locale' => ['required', Rule::in(array_keys($site->locales()))],
            'subject' => match ($channel) {
                'sms' => ['prohibited'], 'whatsapp' => ['required', 'string', 'regex:/^[a-z0-9_]{1,180}\z/'], default => ['required', 'string', 'max:180'],
            },
            'body' => ['required', 'string', 'max:'.($channel === 'sms' ? 480 : 2000)],
        ], ['subject.regex' => __('A template name has small letters, digits and underscores only.')]);

        if ($unknown = array_diff(EventCatalogue::fields(($data['subject'] ?? '').' '.$data['body']), EventCatalogue::all()[$event]['fields'])) {
            throw new DomainRuleViolation(__('This event has no :field. Use only the words in the list.', ['field' => '{'.implode('}, {', $unknown).'}']));
        }

        // Without it the receiver gets a message about a code, but no code.
        if ($event === 'delivery.code' && ! in_array('code', EventCatalogue::fields($data['body']), true)) {
            throw new DomainRuleViolation(__('The text must contain {code}.'));
        }

        MessageText::query()->updateOrCreate(['event' => $event, 'audience' => $audience, 'channel' => $channel, 'locale' => $data['locale']], ['subject' => $data['subject'] ?? null, 'body' => $data['body']]);
        $this->audit->record('notifications.text', "Changed the text of {$event} for {$audience} by {$channel} ({$data['locale']})");

        return back()->with('status', __('Text saved.'));
    }

    public function resetText(Request $request, string $event, string $audience, string $channel): RedirectResponse
    {
        $this->known($event, $audience, $channel);
        MessageText::query()->where(compact('event', 'audience', 'channel'))->where('locale', $request->validate(['locale' => ['required', 'string', 'max:5']])['locale'])->delete();
        $this->audit->record('notifications.text', "Went back to the standard text of {$event} for {$audience} by {$channel}");

        return back()->with('status', __('The standard text is used again.'));
    }

    public function channels(): View
    {
        return view('tenant.notifications.channels', ['channels' => $this->channels]);
    }

    public function saveChannel(Request $request, string $channel): RedirectResponse
    {
        $own = $this->channels->own($channel);
        $fields = Channels::SETTINGS[$channel];
        $data = $request->validate([
            'is_active' => ['nullable', 'boolean'],
            // A secret is never shown again, so an empty field means: keep it.
            ...array_map(fn ($f) => [$f[2] && ! ($f[1] && $own) ? 'required' : 'nullable', 'string', 'max:500'], $fields),
            ...($channel === 'email' ? ['from' => ['required', 'email:rfc', 'max:191'], 'port' => ['required', Rule::in(EmailChannel::PORTS)], 'host' => ['required', 'string', 'max:191', 'regex:/^[A-Za-z0-9.-]+\z/']] : []),
        ]);

        if ($channel === 'email') {
            PublicAddress::of($data['host']);
        }

        $settings = [];

        foreach ($fields as $key => [, $secret]) {
            $settings[$key] = $data[$key] ?? ($secret ? $own?->settings[$key] ?? null : null);
        }

        // A password must not follow to another server.
        if ($channel === 'email' && $own && ($own->settings['host'] ?? null) !== $settings['host'] && ! filled($data['password'] ?? null) && filled($settings['password'])) {
            throw new DomainRuleViolation(__('Enter the password again, because the server has changed.'));
        }

        MessageChannel::query()->updateOrCreate(['channel' => $channel], ['settings' => $settings, 'is_active' => (bool) ($data['is_active'] ?? false), 'tested_at' => null]);
        $this->audit->record('notifications.channel', "Changed the settings for sending by {$channel}", null, [], ['is_active' => (bool) ($data['is_active'] ?? false)]);

        return back()->with('status', __('Saved. Send a test message to see whether it works.'));
    }

    /** Sent while the person waits, with what the provider says. */
    public function test(Request $request, string $channel, TenantContext $context, Site $site): RedirectResponse
    {
        $to = trim((string) $request->validate(['to' => ['required', 'string', 'max:191'], 'template' => [$channel === 'whatsapp' ? 'required' : 'nullable', 'string', 'max:180']])['to']);
        $own = $this->channels->own($channel) ?? throw new DomainRuleViolation(__('Save the settings first.'));
        $address = $channel === 'email' ? filter_var($to, FILTER_VALIDATE_EMAIL) : Phone::international($to, $context->tenantOrFail()->country);

        if (! $address) {
            throw new DomainRuleViolation($channel === 'email' ? __('This is not an email address.') : __('This is not a phone number.'));
        }

        $message = new Message(['channel' => $channel, 'recipient' => $address, 'locale' => $site->settings()->default_locale, 'event' => 'test', 'audience' => 'test', 'subject' => $channel === 'whatsapp' ? $request->input('template') : __('Test message'), 'body' => __('This is a test message from :name. Sending works.', ['name' => $context->tenantOrFail()->name]), 'values' => []]);

        try {
            $this->channels->sender($channel)->send($message, $own->settings);
        } catch (Sending $e) {
            throw new DomainRuleViolation(__('It did not go out: :reason', ['reason' => $e->getMessage()]));
        }

        $own->update(['tested_at' => now()]);

        return back()->with('status', __('Sent to :address. See whether it arrives.', ['address' => $address]));
    }

    public function log(Request $request): View
    {
        $f = $request->validate(['channel' => ['nullable', Rule::in(array_keys(EventCatalogue::CHANNELS))], 'state' => ['nullable', Rule::in(array_keys(Message::STATES))], 'q' => ['nullable', 'string', 'max:100']]);

        return view('tenant.notifications.log', ['f' => $f, 'messages' => Message::query()->with('shipment')->when($f['channel'] ?? null, fn ($q, $v) => $q->where('channel', $v), fn ($q) => $q->where('channel', '!=', 'inbox'))->when($f['state'] ?? null, fn ($q, $v) => $q->where('state', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('recipient', Str::lower($v))->orWhereHas('shipment', fn ($s) => $s->where('tracking_no', strtoupper($v)))))->orderByDesc('id')->simplePaginate(50)->withQueryString()]);
    }

    public function again(Message $message): RedirectResponse
    {
        if ($message->state !== 'failed') {
            throw new DomainRuleViolation(__('Only a failed message can be sent again.'));
        }

        if ($message->event === 'delivery.code') {
            throw new DomainRuleViolation(__('The code is no longer known. Send a new one from the run or the shipment.'));
        }

        // Of two people who click at the same time one sends it.
        if (Message::query()->whereKey($message->id)->where('state', 'failed')->update(['state' => 'waiting', 'attempts' => 0, 'next_at' => now()->addMinutes(10)]) === 1) {
            SendMessage::dispatch($message->id, 0);
        }

        return back()->with('status', __('It is being sent again.'));
    }

    private function known(string $event, string $audience, string $channel): void
    {
        abort_unless(isset(EventCatalogue::all()[$event]['to'][$audience]) && in_array($channel, self::channelsOf($audience), true), 404);
    }
}
