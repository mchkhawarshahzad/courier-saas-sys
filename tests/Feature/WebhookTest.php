<?php

namespace Tests\Feature;

use App\Core\Http\PublicAddress;
use App\Modules\Api\CallWebhook;
use App\Modules\Api\Models\ApiKey;
use App\Modules\Api\Models\WebhookDelivery;
use App\Modules\Api\Models\WebhookEndpoint;
use App\Modules\Api\Notifications\WebhookSwitchedOff;
use App\Modules\Api\Webhooks;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Messaging\Models\Happening;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Api;
use Tests\Support\Finance;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use Api, Finance, RefreshDatabase;

    private const URL = 'https://93.184.216.34/courier';

    private Tenant $tenant;

    private Branch $branch;

    private Merchant $merchant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->branch = $this->branch($this->tenant, 'LHE');
        $this->rates($this->tenant);
        $this->merchant = $this->merchant($this->tenant, ['billing_type' => 'account']);
        $this->user = $this->portalUser($this->tenant, $this->merchant);
    }

    private function endpoint(?array $events = null): WebhookEndpoint
    {
        return $this->in($this->tenant, fn () => app(Webhooks::class)->subscribe($this->user, $this->merchant, self::URL, $events ?? array_keys(Happening::KINDS)));
    }

    private function parcel()
    {
        return $this->book($this->tenant, $this->branch, ['merchant' => $this->merchant->ulid, 'payment_method' => 'account', 'cod_amount' => '3000', 'order_ref' => 'W-1']);
    }

    public function test_events_arrive_signed_and_each_once(): void
    {
        $t = $this->tenant;
        $w = $this->endpoint();
        Http::fake(['*' => Http::response('thanks', 200)]);
        $s = $this->parcel();
        $this->scanIn($t, $this->branch, $s);
        $this->book($t, $this->branch, ['merchant' => $this->merchant($t, ['business_name' => 'Other', 'billing_type' => 'account'])->ulid, 'payment_method' => 'account']);

        $sent = Http::recorded()->map(fn ($pair) => $pair[0])->values();
        $this->assertSame(['shipment.booked', 'shipment.status_changed'], $sent->map(fn (Request $r) => $r->header('X-Courier-Event')[0])->all(), 'Nothing about the other merchant.');
        foreach ($sent as $r) {
            preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $r->header('X-Courier-Signature')[0], $m);
            $this->assertSame(hash_hmac('sha256', $m[1].'.'.$r->body(), $w->secret), $m[2]);
        }
        $event = json_decode($sent[1]->body(), true);
        $this->assertSame(['number' => $s->tracking_no, 'order_ref' => 'W-1', 'status' => 'received_origin'], array_slice($event['data'], 0, 3));
        $this->assertSame(['amount' => '3000.0000', 'currency' => 'PKR'], $event['data']['cash_on_delivery']);
        $this->assertNotSame(json_decode($sent[0]->body())->id, $event['id']);

        DB::table('happenings')->update(['spread_at' => null, 'created_at' => now()->subMinutes(5)]);
        $this->artisan('messages:sweep');
        Http::assertSentCount(2);
        $this->assertStringNotContainsString($w->secret, DB::table('webhook_endpoints')->value('secret'));
    }

    public function test_it_tries_again_with_growing_pauses_and_gives_up_after_three_days(): void
    {
        $t = $this->tenant;
        $w = $this->endpoint();
        $this->parcel();
        Queue::fake();
        Notification::fake();
        Http::fake(['*' => Http::response('', 500)]);
        $d = $this->in($t, function () use ($w) {
            $d = app(Webhooks::class)->ping($w);
            foreach (range(0, 7) as $n) {
                app()->call([new CallWebhook($d->id, $n), 'handle']);
            }

            return $d->refresh();
        });
        $this->assertSame(['failed', 8, 500], [$d->state, $d->attempts, $d->status]);
        $this->assertSame(CallWebhook::WAITS, Queue::pushed(CallWebhook::class)->pluck('delay')->filter()->values()->all());
        $this->assertTrue($this->in($t, fn () => $w->refresh())->is_active);

        $this->travel(73)->hours();
        $again = $this->in($t, fn () => app(Webhooks::class)->ping($w));
        $this->in($t, fn () => app()->call([new CallWebhook($again->id, 0), 'handle']));
        $this->assertFalse($this->in($t, fn () => $w->refresh())->is_active);
        Notification::assertSentTo($this->user, WebhookSwitchedOff::class);

        // Switched on again it has three days once more.
        $this->in($t, fn () => app(Webhooks::class)->change($w, ['is_active' => true]));
        $this->assertNull($this->in($t, fn () => $w->refresh())->failing_since);
    }

    public function test_only_the_public_internet_can_be_called(): void
    {
        $t = $this->tenant;
        $this->signIn($t, $this->user);
        foreach (['http://93.184.216.34/', 'https://127.0.0.1/', 'https://10.1.2.3/', 'https://[::1]/', 'https://169.254.169.254/latest/', 'https://user:pw@93.184.216.34/', 'https://93.184.216.34:22/', 'https://localhost/', 'https://0x7f.1/', 'https://[::ffff:127.0.0.1]/', 'https://[fd00::1]/', 'https://100.64.0.1/'] as $url) {
            $response = $this->call_('post', $this->url($t, '/merchant/api/webhooks'), ['url' => $url, 'events' => ['shipment.booked']]);
            $this->assertTrue(session()->has('error') || session()->has('errors'), $url.' was accepted: '.$response->getStatusCode());
        }
        $this->assertSame(0, DB::table('webhook_endpoints')->count());

        // Allowed when it was entered, and pointing inside when it is called.
        $w = $this->endpoint();
        DB::table('webhook_endpoints')->update(['url' => 'https://192.168.1.1/']);
        Http::fake();
        $d = $this->in($t, fn () => app(Webhooks::class)->ping($w));
        Http::assertNothingSent();
        $this->assertStringContainsString('not on the public internet', $this->in($t, fn () => $d->refresh()->error));
        $options = (new \ReflectionProperty(PendingRequest::class, 'options'))->getValue(PublicAddress::http(self::URL));
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame(['93.184.216.34:443:93.184.216.34'], $options['curl'][CURLOPT_RESOLVE]);
    }

    public function test_the_merchant_manages_keys_and_webhooks_and_nobody_else(): void
    {
        $t = $this->tenant;
        Http::fake(['*' => Http::response('', 200)]);
        $this->signIn($t, $this->user);
        $page = $this->url($t, '/merchant/api');
        $this->call_('get', $page)->assertOk()->assertSee('No keys yet');
        $this->call_('post', "{$page}/keys", ['name' => 'Shop'])->assertSessionHasErrors('scopes');
        $this->call_('post', "{$page}/keys", ['name' => 'Shop', 'scopes' => ['shipments.read', 'webhooks.manage']])->assertRedirect();
        $this->token = session('secret')['value'];
        $this->call_('get', $page)->assertSee($this->token)->assertSee('Shop');
        $this->call_('get', $page)->assertDontSee($this->token);
        $made = $this->api($t, 'POST', '/webhooks', ['url' => self::URL, 'events' => ['shipment.booked', 'nonsense']])->assertCreated()->assertJsonPath('data.events', ['shipment.booked']);
        $this->assertStringNotContainsString('whsec_', $this->api($t, 'GET', '/webhooks')->assertOk()->getContent());
        $id = $made->json('data.id');

        $this->signIn($t, $this->user);
        $this->call_('post', "{$page}/webhooks/{$id}/ping")->assertRedirect();
        $d = $this->in($t, fn () => WebhookDelivery::query()->sole());
        $this->call_('get', "{$page}/webhooks/{$id}")->assertOk()->assertSee('ping');
        $this->call_('post', "{$page}/webhooks/{$id}/deliveries/{$d->ulid}")->assertSessionHas('status');
        $this->assertSame(2, count(Http::recorded()));
        $this->call_('get', "{$page}/log")->assertOk()->assertSee('/webhooks');

        // Another merchant, and an employee without the right.
        $other = $this->portalUser($t, $this->merchant($t, ['business_name' => 'Other']), 'merchant_admin', 'Omar Other');
        $this->signIn($t, $other);
        $key = $this->in($t, fn () => ApiKey::query()->sole());
        $this->call_('get', "{$page}/webhooks/{$id}")->assertNotFound();
        $this->call_('delete', "{$page}/webhooks/{$id}")->assertNotFound();
        $this->call_('delete', "{$page}/keys/{$key->ulid}")->assertNotFound();
        $this->call_('get', "{$page}/log")->assertOk()->assertSee('No requests found');
        $this->signIn($t, $this->portalUser($t, $this->merchant, 'merchant_employee', 'Omar Clerk'))->call_('get', $page)->assertForbidden();

        // Staff stop a stolen key.
        $this->signIn($t, $this->owner($t));
        $this->call_('get', $this->url($t, "/app/merchants/{$this->merchant->ulid}"))->assertOk()->assertSee('API keys')->assertDontSee('API: Shop');
        $this->call_('delete', $this->url($t, "/app/merchants/{$this->merchant->ulid}/keys/{$key->ulid}"))->assertSessionHas('status');
        $this->api($t, 'GET', '/webhooks')->assertUnauthorized();
    }
}
