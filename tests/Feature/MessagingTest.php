<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\DeliveryCodes;
use App\Modules\Finance\Invoicing;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Messaging\Channels\SmsChannel;
use App\Modules\Messaging\EventCatalogue;
use App\Modules\Messaging\MessageMail;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageChannel;
use App\Modules\Messaging\Models\PushSubscription;
use App\Modules\Messaging\Phone;
use App\Modules\Messaging\SendMessage;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Minishlink\WebPush\VAPID;
use RuntimeException;
use Tests\Support\Finance;
use Tests\TestCase;

class MessagingTest extends TestCase
{
    use Finance, RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->branch = $this->branch($this->tenant, 'LHE');
        $this->rates($this->tenant);
        Mail::fake();
    }

    private function twilio(): void
    {
        $this->in($this->tenant, fn () => MessageChannel::create(['channel' => 'sms', 'is_active' => true, 'settings' => ['sid' => 'AC1', 'token' => 'secret-token', 'from' => '+15005550006']]));
    }

    private function fresh(Message $m): Message
    {
        return $this->in($this->tenant, fn () => $m->refresh());
    }

    /** @return list<string> */
    private function told(string $channel): array
    {
        return $this->in($this->tenant, fn () => Message::query()->where('channel', $channel)->orderBy('id')->get()->map(fn ($m) => "{$m->event} {$m->audience}")->all());
    }

    public function test_each_person_hears_what_concerns_them_once(): void
    {
        $t = $this->tenant;
        $this->twilio();
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201)]);
        $merchant = $this->merchant($t, ['billing_type' => 'account']);
        $boss = $this->portalUser($t, $merchant);
        $clerk = $this->portalUser($t, $merchant, 'merchant_employee', 'Omar Clerk');
        $rider = $this->rider($t, $this->branch);
        $s = $this->book($t, $this->branch, ['destination_branch' => $this->branch->ulid, 'merchant' => $merchant->ulid, 'payment_method' => 'account', 'cod_amount' => '3000', 'receiver' => ['email' => 'Rafiq@Example.com', 'phone' => '0300 5550101']]);
        $this->scanIn($t, $this->branch, $s);
        $this->sendOut($t, $rider, $s);
        $this->handOver($t, $s, ['collected' => '3000']);
        $this->in($t, fn () => app(Invoicing::class)->issue($merchant, 'PKR', $this->owner($t)));

        $this->assertSame(['shipment.out_for_delivery receiver', 'shipment.delivered receiver', 'invoice.issued merchant'], array_values(array_filter($this->told('email'))));
        $this->assertSame(['shipment.out_for_delivery receiver'], $this->told('sms'));
        // Both people of the merchant see shipments, but only one of them money.
        $inbox = fn (User $u) => $this->in($t, fn () => Message::query()->where('channel', 'inbox')->where('user_id', $u->id)->orderBy('id')->pluck('event')->all());
        $this->assertSame(['booking.confirmed', 'shipment.delivered', 'invoice.issued'], $inbox($boss));
        $this->assertSame(['booking.confirmed', 'shipment.delivered'], $inbox($clerk));
        Mail::assertSent(MessageMail::class, fn (MessageMail $m) => $m->hasTo('rafiq@example.com') && $m->hasSubject("Your parcel {$s->tracking_no} arrives today"));
        Http::assertSent(fn (Request $r) => $r['To'] === '+923005550101' && str_contains($r['Body'], 'PKR 3,000.00') && str_contains($r['StatusCallback'], '/hooks/twilio/'));

        // The same happenings again, as after a lost connection to the queue: nobody hears twice.
        $before = DB::table('messages')->count();
        DB::table('happenings')->update(['spread_at' => null, 'created_at' => now()->subMinutes(5)]);
        $this->artisan('messages:sweep')->assertSuccessful();
        $this->assertSame(0, DB::table('happenings')->whereNull('spread_at')->count());
        $this->assertSame($before, DB::table('messages')->count());
    }

    public function test_what_was_undone_is_not_told_and_what_got_lost_is_found(): void
    {
        $t = $this->tenant;
        $s = $this->book($t, $this->branch, ['receiver' => ['email' => 'r@example.com']]);
        $count = DB::table('happenings')->count();

        try {
            $this->in($t, fn () => DB::transaction(function () use ($t, $s) {
                app(StatusMachine::class)->move($s, 'picked_up', $this->owner($t), ['operation_id' => $this->id()]);
                throw new RuntimeException('Power cut');
            }));
        } catch (RuntimeException) {
        }
        $this->assertSame($count, DB::table('happenings')->count());

        // A worker that died in the middle: the row says so, and the sweeper starts it again.
        $m = $this->in($t, fn () => Message::create(['event' => 'shipment.delivered', 'audience' => 'receiver', 'channel' => 'email', 'recipient' => 'r@example.com', 'locale' => 'en', 'subject' => 'S', 'body' => 'B', 'attempts' => 1, 'next_at' => now()->subHour()]));
        $this->artisan('messages:sweep')->assertSuccessful();
        $this->assertSame(['sent', 2], $this->in($t, fn () => [$m->fresh()->state, $m->fresh()->attempts]));
        // Its first job comes back late and finds nothing to do.
        $this->in($t, fn () => app()->call([new SendMessage($m->id, 0), 'handle']));
        $this->assertSame(2, $this->in($t, fn () => $m->fresh()->attempts));

        $this->travel(100)->days();
        $this->artisan('data:prune')->assertSuccessful();
        $this->artisan('messages:prune')->assertSuccessful();
        $this->assertSame([0, 0], [DB::table('messages')->count(), DB::table('happenings')->count()]);
    }

    public function test_a_failed_message_is_tried_again_only_when_that_can_help(): void
    {
        $t = $this->tenant;
        $this->twilio();
        $new = fn () => $this->in($t, fn () => Message::create(['event' => 'shipment.failed', 'audience' => 'receiver', 'channel' => 'sms', 'recipient' => '+923005550101', 'locale' => 'en', 'body' => 'B']));
        $send = fn (Message $m, int $n) => $this->in($t, fn () => app()->call([new SendMessage($m->id, $n), 'handle']));
        Queue::fake();
        Http::fake(['*' => Http::sequence()->push(['code' => 20429, 'message' => 'Too many'], 429)->push([], 503)->push([], 503)->push([], 503)->push([], 503)->push(['code' => 21211, 'message' => 'Not a number'], 400)]);
        $m = $new();
        $send($m, 0);
        Queue::assertPushed(SendMessage::class, fn ($job) => $job->delay === 60);
        $this->assertSame('waiting', $this->fresh($m)->state);
        foreach ([1, 2, 3, 4] as $n) {
            $send($m, $n);
        }
        $this->assertSame(['failed', 5], [$this->fresh($m)->state, $m->attempts]);
        Queue::assertPushed(SendMessage::class, 4);

        $wrong = $new();
        $send($wrong, 0);
        $this->assertSame('failed', $this->fresh($wrong)->state);
        $this->assertStringContainsString('21211', $wrong->error);

        // Staff can start it again, once.
        $this->signIn($t, $this->owner($t))->call_('post', $this->url($t, "/app/notifications/log/{$wrong->ulid}"))->assertSessionHas('status');
        $this->call_('post', $this->url($t, "/app/notifications/log/{$wrong->ulid}"))->assertSessionHas('error');
    }

    public function test_the_delivery_code_reaches_the_receiver_and_no_record(): void
    {
        $t = $this->tenant;
        $this->twilio();
        Http::fake(['*' => Http::response(['sid' => 'SM1'], 201)]);
        $s = $this->ready($t, $this->branch, ['receiver' => ['email' => null, 'phone' => '0300 5550101']]);
        $this->assertTrue($this->in($t, fn () => app(DeliveryCodes::class)->send($s)), 'A phone number is enough now.');
        $code = null;
        Http::assertSent(function (Request $r) use (&$code) {
            return preg_match('/^(\d{6}) is the code/', $r['Body'], $m) === 1 && $code = $m[1];
        });
        $this->assertStringNotContainsString($code, DB::table('messages')->get()->toJson());
        $this->in($t, fn () => app(DeliveryCodes::class)->verify($s, $code));
        $this->signIn($t, $this->owner($t))->call_('get', $this->url($t, '/app/notifications/log'))->assertSee('••••••')->assertDontSee($code);

        $nobody = $this->ready($t, $this->branch, ['receiver' => ['email' => null, 'phone' => '12']]);
        $this->assertFalse($this->in($t, fn () => app(DeliveryCodes::class)->send($nobody)));
    }

    public function test_people_and_the_company_choose(): void
    {
        $t = $this->tenant;
        $merchant = $this->merchant($t, ['billing_type' => 'account']);
        $user = $this->portalUser($t, $merchant);
        $this->signIn($t, $user);
        $this->call_('get', $this->url($t, '/merchant/messages/settings'))->assertOk()->assertSee('Invoice generated')->assertDontSee('aria-label="Delivered, SMS"', false);
        $this->call_('put', $this->url($t, '/merchant/messages/settings'), ['on' => ['booking.confirmed|email', 'delivery.code|email']])->assertSessionHas('status');
        $book = fn () => $this->book($t, $this->branch, ['merchant' => $merchant->ulid, 'payment_method' => 'account', 'receiver' => ['email' => 'r@example.com']]);
        $book();
        $this->assertSame([['email', 'booking.confirmed']], $this->in($t, fn () => Message::query()->get()->map(fn ($m) => [$m->channel, $m->event])->all()));

        // The company switches everything off for receivers, and changes a text.
        $this->signIn($t, $this->owner($t))->call_('get', $this->url($t, '/app/notifications'))->assertOk();
        $this->call_('put', $this->url($t, '/app/notifications'), ['on' => ['shipment.out_for_delivery|receiver|email']])->assertSessionHas('status');
        $url = $this->url($t, '/app/notifications/texts/shipment.out_for_delivery/receiver/email');
        $this->call_('get', $url)->assertOk()->assertSee('{number}');
        $this->call_('put', $url, ['locale' => 'en', 'subject' => 'Today: {number}', 'body' => 'Dear {name}, {secret}'])->assertSessionHas('error');
        $this->call_('put', $url, ['locale' => 'en', 'subject' => 'Today: {number}', 'body' => 'Dear {name}, today.'])->assertSessionHas('status');
        $rider = $this->rider($t, $this->branch);
        $s = $this->ready($t, $this->branch, ['receiver' => ['name' => '{amount} <b>Rafiq</b>', 'email' => 'r@example.com']]);
        $this->sendOut($t, $rider, $s);
        $this->fails($t, $s, 'unavailable');
        $sent = $this->in($t, fn () => Message::query()->where('shipment_id', $s->id)->get());
        $this->assertSame(['shipment.out_for_delivery'], $sent->pluck('event')->all());
        $this->assertSame('Dear {amount} <b>Rafiq</b>, today.', $sent[0]->body, 'A name is not a text to fill in.');
        $this->assertStringContainsString('&lt;b&gt;Rafiq', $this->in($t, fn () => (new MessageMail($sent[0], $t, 'x@example.com'))->render()));

        // The receiver wants no more of them. Opening the link alone does nothing.
        $stop = $this->url($t, "/messages/{$sent[0]->ulid}/stop");
        $this->call_('get', $stop)->assertOk()->assertSee('r@example.com');
        $this->assertSame(0, DB::table('message_optouts')->count());
        $this->call_('post', $stop)->assertRedirect();
        $again = $this->ready($t, $this->branch, ['receiver' => ['email' => 'R@example.com']]);
        $this->sendOut($t, $rider, $again);
        $this->assertSame(0, $this->in($t, fn () => Message::query()->where('shipment_id', $again->id)->count()));
        $this->assertTrue($this->in($t, fn () => app(DeliveryCodes::class)->send($again)), 'Without the code there is no parcel.');
    }

    public function test_messages_are_private(): void
    {
        $t = $this->tenant;
        $one = $this->merchant($t);
        $two = $this->merchant($t, ['business_name' => 'Second']);
        $mine = $this->portalUser($t, $one);
        $theirs = $this->portalUser($t, $two, 'merchant_admin', 'Omar Second');
        $this->book($t, $this->branch, ['merchant' => $one->ulid]);
        $m = $this->in($t, fn () => Message::query()->where('user_id', $mine->id)->sole());
        $this->signIn($t, $theirs)->call_('get', $this->url($t, '/merchant/messages'))->assertOk()->assertSee('No messages yet');
        $this->call_('get', $this->url($t, "/merchant/messages/{$m->ulid}"))->assertNotFound();
        $this->signIn($t, $mine)->call_('get', $this->url($t, '/merchant/messages'))->assertSee($m->subject);
        $this->call_('get', $this->url($t, "/merchant/messages/{$m->ulid}"))->assertRedirect();
        $this->assertNotNull($this->fresh($m)->read_at);

        $other = $this->tenant('beta');
        $this->signIn($other, $this->owner($other))->call_('get', $this->url($other, '/app/notifications/log?channel=inbox'))->assertOk()->assertDontSee($m->subject);
        $this->call_('post', $this->url($other, "/app/notifications/log/{$m->ulid}"))->assertNotFound();
        $this->signIn($t, $this->staff($t, 'booking_officer'))->call_('get', $this->url($t, '/app/notifications'))->assertForbidden();
        $this->signIn($t, $this->staff($t, 'support_agent', 'Sara Agent'))->call_('put', $this->url($t, '/app/notifications'), [])->assertForbidden();
    }

    public function test_accounts_of_providers_are_kept_secret_and_tried_out(): void
    {
        $t = $this->tenant;
        $this->signIn($t, $this->owner($t));
        $url = $this->url($t, '/app/notifications/channels');
        $this->call_('put', "{$url}/sms", ['sid' => 'AC1', 'from' => '+1500'])->assertSessionHasErrors('token');
        $this->call_('put', "{$url}/sms", ['sid' => 'AC1', 'token' => 'very-secret', 'from' => '+1500', 'is_active' => '1'])->assertSessionHas('status');
        $this->assertStringNotContainsString('very-secret', DB::table('message_channels')->value('settings').DB::table('audit_logs')->get()->toJson());
        $this->call_('get', $url)->assertOk()->assertSee('AC1')->assertDontSee('very-secret');
        $this->call_('put', "{$url}/sms", ['sid' => 'AC2', 'from' => '+1500', 'is_active' => '1'])->assertSessionHas('status');
        $this->assertSame('very-secret', $this->in($t, fn () => MessageChannel::query()->sole()->settings['token']));

        Http::fake(['*' => Http::sequence()->push(['code' => 20003, 'message' => 'Authenticate'], 401)->push(['sid' => 'SM9'], 201)]);
        $this->call_('post', "{$url}/sms/test", ['to' => '0300 5550101'])->assertSessionHas('error', fn ($e) => str_contains($e, 'Authenticate'));
        $this->assertNull($this->in($t, fn () => MessageChannel::query()->sole()->tested_at));
        $this->call_('post', "{$url}/sms/test", ['to' => '0300 5550101'])->assertSessionHas('status');
        $this->assertNotNull($this->in($t, fn () => MessageChannel::query()->sole()->tested_at));

        // Mail servers inside our own network are out of reach.
        foreach (['127.0.0.1', 'localhost', '169.254.169.254', '10.0.0.5'] as $host) {
            $this->call_('put', "{$url}/email", ['host' => $host, 'port' => '587', 'from' => 'a@example.com', 'is_active' => '1'])->assertSessionHas('error');
        }
    }

    public function test_providers_report_what_arrived_with_a_signature(): void
    {
        $t = $this->tenant;
        $this->twilio();
        $make = fn (string $channel, string $id) => $this->in($t, fn () => Message::create(['event' => 'shipment.failed', 'audience' => 'receiver', 'channel' => $channel, 'recipient' => '+923005550101', 'locale' => 'en', 'body' => 'B', 'state' => 'sent', 'provider_id' => $id]));
        $m = $make('sms', 'SM1');
        $url = $this->url($t, "/hooks/twilio/{$m->ulid}");
        $fields = ['MessageSid' => 'SM1', 'MessageStatus' => 'delivered'];
        $this->post($url, $fields, ['X-Twilio-Signature' => 'wrong'])->assertForbidden();
        $this->assertSame('sent', $this->fresh($m)->state);
        $this->post($url, $fields, ['X-Twilio-Signature' => SmsChannel::signature($t->url("/hooks/twilio/{$m->ulid}"), $fields, 'secret-token')])->assertNoContent();
        $this->assertSame('delivered', $this->fresh($m)->state);

        $hook = $this->url($t, '/hooks/whatsapp');
        $this->call_('get', $hook.'?hub.mode=subscribe&hub.verify_token=&hub.challenge=1')->assertForbidden();
        $this->in($t, fn () => MessageChannel::create(['channel' => 'whatsapp', 'is_active' => true, 'settings' => ['number_id' => '1', 'token' => 'T', 'secret' => 'S', 'verify' => 'V']]));
        $this->assertSame('42', $this->call_('get', $hook.'?hub.mode=subscribe&hub.verify_token=V&hub.challenge=42')->assertOk()->getContent());
        $w = $make('whatsapp', 'wamid.1');
        $body = json_encode(['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.1', 'status' => 'failed', 'errors' => [['code' => 131026, 'title' => 'Undeliverable']]]]]]]]]]);
        $post = fn (string $secret) => tap($this)->flushSession()->call('POST', $hook, server: ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret), 'CONTENT_TYPE' => 'application/json'], content: $body);
        $post('other')->assertForbidden();
        $post('S')->assertNoContent();
        $this->assertSame('failed', $this->fresh($w)->state);
    }

    public function test_whatsapp_sends_the_approved_template_with_the_values_in_order(): void
    {
        $t = $this->tenant;
        $this->in($t, fn () => MessageChannel::create(['channel' => 'whatsapp', 'is_active' => true, 'settings' => ['number_id' => '777', 'token' => 'T', 'secret' => 'S', 'verify' => 'V']]));
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.9']]])]);
        $rider = $this->rider($t, $this->branch);
        $first = $this->ready($t, $this->branch);
        $this->sendOut($t, $rider, $first);
        Http::assertNothingSent();

        $this->signIn($t, $this->owner($t));
        $url = $this->url($t, '/app/notifications/texts/shipment.out_for_delivery/receiver/whatsapp');
        $this->call_('put', $url, ['locale' => 'en', 'subject' => 'Not A Name', 'body' => 'x'])->assertSessionHasErrors('subject');
        $this->call_('put', $url, ['locale' => 'en', 'subject' => 'parcel_today', 'body' => 'Parcel {number} for {name}. Again: {number}'])->assertSessionHas('status');
        $this->call_('get', $url)->assertSee('Parcel {{1}} for {{2}}. Again: {{1}}', false);
        $s = $this->ready($t, $this->branch);
        $this->sendOut($t, $rider, $s);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/777/messages') && $r['to'] === '923005550101' && $r['template']['name'] === 'parcel_today' && $r['template']['language']['code'] === 'en'
            && array_column($r['template']['components'][0]['parameters'], 'text') === [$s->tracking_no, 'Rafiq Receiver']);
        $this->assertSame('wamid.9', $this->in($t, fn () => Message::query()->where('channel', 'whatsapp')->sole()->provider_id));
    }

    /** The browser's half of RFC 8291, written out here, reads what we send. */
    public function test_a_browser_can_read_a_push_message_and_a_closed_one_is_forgotten(): void
    {
        $t = $this->tenant;
        $keys = VAPID::createVapidKeys();
        config(['services.webpush' => ['public' => $keys['publicKey'], 'private' => $keys['privateKey']], 'services.outbound.allow_private' => true]);
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = openssl_pkey_get_details($key)['ec'];
        $public = "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $auth = random_bytes(16);
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $merchant = $this->merchant($t, ['billing_type' => 'account']);
        $user = $this->portalUser($t, $merchant);
        $this->signIn($t, $user);
        $this->call_('postJson', $this->url($t, '/merchant/messages/push'), ['endpoint' => 'https://127.0.0.1/send/abc', 'keys' => ['p256dh' => $b64($public), 'auth' => $b64($auth)]])->assertCreated();
        $body = null;
        Http::fake(function (Request $r) use (&$body, $keys) {
            $body ??= $r->body();
            $this->assertMatchesRegularExpression('/^vapid t=[^,]+, ?k='.preg_quote($keys['publicKey'], '/').'/', $r->header('Authorization')[0]);

            return Http::response('', $r->body() === $body ? 201 : 410);
        });
        $this->in($t, fn () => app(Invoicing::class)->issue($merchant, 'PKR', $this->owner($t)));
        $s = $this->book($t, $this->branch, ['merchant' => $merchant->ulid, 'payment_method' => 'account']);
        $this->scanIn($t, $this->branch, $s);
        $invoice = $this->in($t, fn () => app(Invoicing::class)->issue($merchant, 'PKR', $this->owner($t)));

        $salt = substr($body, 0, 16);
        $sender = substr($body, 21, ord($body[20]));
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$sender), 64)."-----END PUBLIC KEY-----\n";
        $shared = openssl_pkey_derive(openssl_pkey_get_public($pem), $key, 32);
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0".$public.$sender, $auth);
        $sealed = substr($body, 21 + ord($body[20]));
        $plain = openssl_decrypt(substr($sealed, 0, -16), 'aes-128-gcm', hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt), OPENSSL_RAW_DATA, hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt), substr($sealed, -16));
        $message = json_decode(rtrim(rtrim((string) $plain, "\0"), "\x02"), true);
        $this->assertSame("Invoice {$invoice->number}", $message['title'] ?? null);
        $this->assertStringEndsWith("/merchant/invoices/{$invoice->ulid}", $message['url']);

        // The browser was closed for good: the push service answers 410.
        $this->scanIn($t, $this->branch, $this->book($t, $this->branch, ['merchant' => $merchant->ulid, 'payment_method' => 'account']));
        $this->in($t, fn () => app(Invoicing::class)->issue($merchant, 'PKR', $this->owner($t)));
        $this->assertSame(0, $this->in($t, fn () => PushSubscription::query()->count()));
    }

    public function test_every_standard_text_uses_only_words_its_event_has(): void
    {
        foreach (EventCatalogue::all() as $event => $e) {
            foreach ($e['to'] as $audience => $text) {
                foreach (['en', 'ar', 'ur'] as $locale) {
                    $words = fn (string $s) => collect(EventCatalogue::fields($s))->sort()->values()->all();
                    foreach (['subject', 'body'] as $part) {
                        $this->assertSame($words($text[$part]), $words(__($text[$part], [], $locale)), "{$event} {$audience} {$locale}");
                    }
                    $this->assertSame([], array_diff($words($text['subject'].$text['body']), $e['fields']));
                }
            }
        }
        $this->assertSame(['+923001234567', '+971501234567', null, null], [Phone::international('0300-1234567', 'PK'), Phone::international('00971 50 123 4567', 'PK'), Phone::international('12', 'PK'), Phone::international('call me', 'PK')]);
    }
}
