<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shops\Adapters\Magento;
use App\Modules\Shops\ImportOrders;
use App\Modules\Shops\Models\Integration;
use App\Modules\Shops\Models\IntegrationOrder;
use App\Modules\Shops\TellShop;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Api;
use Tests\Support\Finance;
use Tests\TestCase;
use ZipArchive;

/** Shops are played from answers that real ones gave: WooCommerce 5.9 and OpenCart 4.1. */
class ShopTest extends TestCase
{
    use Api, Finance, RefreshDatabase;

    private const URL = 'https://93.184.216.34';

    private Tenant $tenant;

    private Branch $branch;

    private Merchant $merchant;

    private User $user;

    /** @var array<int, array<string, mixed>> what the shop has */
    private array $orders = [];

    private int $broken = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->branch = $this->branch($this->tenant, 'LHE');
        $this->branch($this->tenant, 'KHI', 'Karachi');
        $this->rates($this->tenant);
        $this->merchant = $this->merchant($this->tenant, ['billing_type' => 'account']);
        $this->user = $this->in($this->tenant, fn () => $this->portalUser($this->tenant, $this->merchant)->refresh());
    }

    /** @param  array<string, mixed>  $change */
    private function order(int $id = 13, array $change = []): void
    {
        $this->orders[$id] = array_replace_recursive(json_decode(File::get(base_path('tests/Fixtures/shops/woocommerce-order.json')), true), ['id' => $id, 'number' => (string) $id], $change);
    }

    private function woo(): void
    {
        Http::fake(function (Request $r) {
            $path = str_replace(self::URL.'/wp-json/wc/v3/', '', strtok($r->url(), '?'));

            return match (true) {
                $this->broken > 0 => tap(Http::response(['message' => 'Down'], 503), fn () => $this->broken--),
                $r->header('Authorization') !== ['Basic '.base64_encode('ck_1:cs_1')] => Http::response(['code' => 'woocommerce_rest_authentication_error', 'message' => 'Consumer secret is invalid.'], 401),
                $path === 'webhooks' => Http::response(['id' => random_int(1, 999)], 201),
                $path === 'orders' => Http::response(array_values($this->orders)),
                $path === 'products' => Http::response([['id' => 10, 'weight' => '350'], ['id' => 11, 'weight' => '1200']]),
                str_starts_with($path, 'settings') => Http::response(['value' => 'g']),
                str_ends_with($path, '/notes') => Http::response(['id' => 1], 201),
                $r->method() === 'PUT' => tap(Http::response(['id' => 1]), function () use ($path, $r) {
                    $id = (int) substr($path, 7);
                    $this->orders[$id] = [...$this->orders[$id], ...$r->data()];
                }),
                default => Http::response($this->orders[(int) substr($path, 7)] ?? ['message' => 'Invalid ID.'], isset($this->orders[(int) substr($path, 7)]) ? 200 : 404),
            };
        });
    }

    /** @return array<string, string> */
    private function form(array $change = []): array
    {
        return ['provider' => 'woocommerce', 'name' => 'Main shop', 'store_url' => self::URL, 'key' => 'ck_1', 'secret' => 'cs_1', 'book' => 'auto', 'service' => 'STD', 'address' => '', 'weight' => '1', 'statuses' => 'processing', 'cod' => 'cod', 'delivered' => 'completed', 'returned' => '', ...$change];
    }

    private function connect(array $change = []): Integration
    {
        $this->signIn($this->tenant, $this->user)->post($this->url($this->tenant, '/merchant/shops'), $this->form($change))->assertSessionHasNoErrors()->assertSessionMissing('error');

        return $this->in($this->tenant, fn () => Integration::query()->latest('id')->firstOrFail());
    }

    private function hook(Integration $shop, int $id, ?string $secret = null)
    {
        $body = json_encode(['id' => $id, 'status' => 'whatever', 'total' => '1.00']);
        $this->flushSession();
        $sign = base64_encode(hash_hmac('sha256', $body, $secret ?? $this->in($this->tenant, fn () => $shop->refresh()->credentials['hook_secret']), true));

        return $this->call('POST', $this->url($this->tenant, "/hooks/shops/{$shop->ulid}"), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WC_WEBHOOK_SIGNATURE' => $sign], content: $body);
    }

    private function round(Integration $shop): void
    {
        $this->in($this->tenant, fn () => app()->call([new ImportOrders($shop->id), 'handle']));
    }

    private function row(int $id = 13): IntegrationOrder
    {
        return $this->in($this->tenant, fn () => IntegrationOrder::query()->with('shipment')->where('external_id', $id)->firstOrFail());
    }

    public function test_an_order_becomes_one_shipment_however_it_arrives(): void
    {
        $this->woo();
        $shop = $this->connect();
        $this->assertTrue($shop->is_active);
        $this->order();
        $this->hook($shop, 13)->assertNoContent();
        $this->hook($shop, 13)->assertNoContent();
        $this->round($shop);
        $s = $this->row()->shipment;
        $this->assertSame(['shop', '13', 'Sana Mirza', 'Karachi', '4900.5000', '1.900'], [$s->source, $s->order_ref, $s->receiver_name, $s->receiver_city, $s->cod_amount, $s->actual_weight]);
        $this->assertSame('Tea & Honey "Gift"', $this->row()->data['items'][1]['name']);
        $this->in($this->tenant, fn () => $this->assertSame(1, Shipment::query()->count()));

        // The shop heard the number once, though it was asked three times.
        $notes = Http::recorded(fn (Request $r) => str_ends_with($r->url(), 'orders/13/notes'));
        $this->assertCount(1, $notes);
        $this->assertStringContainsString($s->tracking_no, $notes->first()[0]['note']);
        $this->assertSame(['done', false], [$this->row()->tell_state, $this->row()->shipped_told_at === null]);
        $this->assertStringNotContainsString('cs_1', DB::table('integrations')->value('credentials'));
    }

    public function test_a_webhook_without_the_right_signature_changes_nothing(): void
    {
        $this->woo();
        $shop = $this->connect();
        $this->order();
        $this->hook($shop, 13, 'guess')->assertForbidden();
        $this->call('POST', $this->url($this->tenant, "/hooks/shops/{$shop->ulid}"), content: '{"id":13}')->assertForbidden();
        $this->call('POST', $this->url($this->tenant, "/hooks/shops/{$shop->ulid}"), content: 'webhook_id=5')->assertNoContent();
        $this->post($this->url($this->tenant('beta'), "/hooks/shops/{$shop->ulid}"))->assertNotFound();
        $this->in($this->tenant, function () use ($shop) {
            $this->assertSame(0, IntegrationOrder::query()->count());
            $this->assertSame(2, DB::table('integration_logs')->where('integration_id', $shop->id)->where('direction', 'in')->where('is_ok', false)->count());
        });

        // A true signature with invented content brings only what the shop itself says.
        $this->hook($shop, 13)->assertNoContent();
        $this->assertSame('4900.5000', $this->row()->data['due']);
    }

    public function test_only_orders_that_can_be_sent_are_taken(): void
    {
        $this->woo();
        $shop = $this->connect(['book' => 'manual']);
        $this->order(1, ['status' => 'pending']);
        $this->order(2, ['payment_method' => 'bacs', 'date_paid_gmt' => '2026-12-25T10:00:00']);
        $this->order(3, ['status' => 'cancelled']);
        $this->order(4);
        $this->round($shop);
        $this->in($this->tenant, fn () => $this->assertSame(['2', '4'], IntegrationOrder::query()->orderBy('id')->pluck('external_id')->all()));
        $this->assertSame(['waiting', '0.0000'], [$this->row(2)->state, $this->row(2)->data['due']]);
        $this->orders[4]['status'] = 'cancelled';
        $this->round($shop);
        $this->assertSame('gone', $this->row(4)->state);

        $page = "/merchant/shops/{$shop->ulid}";
        $this->signIn($this->tenant, $this->user)->get($this->url($this->tenant, $page))->assertOk()->assertSee('Sana Mirza');
        $this->post($this->url($this->tenant, "{$page}/orders"), ['do' => 'ignore', 'orders' => [$this->row(2)->ulid]])->assertSessionHas('status');
        $this->round($shop);
        $this->assertSame('ignored', $this->row(2)->state, 'Left out stays left out.');
        $this->post($this->url($this->tenant, "{$page}/orders"), ['do' => 'restore', 'orders' => [$this->row(2)->ulid]]);
        $this->post($this->url($this->tenant, "{$page}/orders"), ['do' => 'book', 'orders' => [$this->row(2)->ulid]])->assertSessionHas('status', '1 order booked.');
        $this->assertSame('0.0000', $this->row(2)->shipment->cod_amount);
        foreach (['', '?state=booked', '?state=untold', '/settings', '/log', '/log?errors=1', "/orders/{$this->row(2)->ulid}"] as $more) {
            $this->get($this->url($this->tenant, $page.$more))->assertOk();
        }
    }

    public function test_what_cannot_be_booked_waits_with_its_reason_and_can_be_put_right(): void
    {
        $this->woo();
        $shop = $this->connect();
        $this->order(13, ['billing' => ['phone' => ''], 'shipping' => ['phone' => '']]);
        $this->round($shop);
        $this->assertSame('problem', $this->row()->state);
        $this->assertStringContainsString('phone', $this->row()->reason);
        $this->round($shop);
        $this->assertSame('problem', $this->row()->state);

        $url = $this->url($this->tenant, "/merchant/shops/{$shop->ulid}/orders/{$this->row()->ulid}");
        $this->signIn($this->tenant, $this->user)->get($url)->assertOk()->assertSee('phone');
        $good = ['receiver' => ['name' => 'Sana Mirza', 'phone' => '+92 300 5550101', 'line1' => '12 Mall Road', 'city' => 'Karachi', 'country' => 'PK'], 'weight' => '2', 'due' => '4900.5', 'service' => 'STD', 'book' => 1];
        $this->put($url, [...$good, 'receiver' => ['name' => ''] + $good['receiver']])->assertSessionHasErrors('receiver.name');
        $this->put($url, $good)->assertSessionHas('status', 'The order is booked.');
        $this->round($shop);
        $this->assertSame(['booked', '2.000'], [$this->row()->state, $this->row()->shipment->actual_weight]);

        // Another currency than the one we collect.
        $this->order(20, ['currency' => 'USD']);
        $this->round($shop);
        $this->assertStringContainsString('USD', $this->row(20)->reason);
    }

    public function test_the_shop_hears_of_delivery_cash_and_return(): void
    {
        $this->woo();
        $shop = $this->connect();
        $this->order();
        $this->order(14, ['payment_method' => 'bacs', 'date_paid_gmt' => '2026-12-25T10:00:00']);
        $this->round($shop);
        [$paid, $back] = [$this->row()->shipment, $this->row(14)->shipment];
        $this->deliver($this->tenant, $paid, $this->branch, $this->in($this->tenant, fn () => Branch::query()->where('code', 'KHI')->firstOrFail()));
        $this->assertSame(['completed', true, 'delivered'], [$this->orders[13]['status'], $this->orders[13]['set_paid'], $this->row()->result_told]);

        foreach ([['received_origin', $this->branch], ['return_initiated', null], ['returning', null], ['returned', null]] as [$to, $at]) {
            $this->move($this->tenant, $back, $to, $at);
        }
        $this->assertSame(['processing', 'returned', 'done'], [$this->orders[14]['status'], $this->row(14)->result_told, $this->row(14)->tell_state]);
        $this->assertCount(4, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/notes')));
    }

    public function test_what_the_shop_did_not_hear_is_tried_again_and_can_be_repeated_by_hand(): void
    {
        $this->woo();
        $shop = $this->connect(['book' => 'manual']);
        $this->order();
        $this->round($shop);
        Queue::fake([TellShop::class]);
        $this->post($this->url($this->tenant, "/merchant/shops/{$shop->ulid}/orders"), ['do' => 'book', 'orders' => [$this->row()->ulid]]);
        $try = fn (int $n) => $this->in($this->tenant, fn () => app()->call([new TellShop($this->row()->id, $n), 'handle']));
        $this->broken = 100;
        foreach (range(0, 6) as $n) {
            $try($n);
            $try($n); // The same job twice does nothing the second time.
        }
        $this->assertSame(['failed', 7], [$this->row()->tell_state, $this->row()->tell_attempts]);
        $this->assertStringContainsString('503', $this->row()->tell_error);
        $this->assertSame(TellShop::WAITS, Queue::pushed(TellShop::class)->pluck('delay')->filter()->values()->all());
        $this->get($this->url($this->tenant, "/merchant/shops/{$shop->ulid}?state=untold"))->assertSee('The shop does not know');

        $this->broken = 0;
        $this->post($this->url($this->tenant, "/merchant/shops/{$shop->ulid}/orders/{$this->row()->ulid}/tell"))->assertSessionHas('status');
        $try(0);
        $this->assertSame('done', $this->row()->tell_state);
        $this->post($this->url($this->tenant, "/merchant/shops/{$shop->ulid}/orders/{$this->row()->ulid}/tell"))->assertSessionHas('error');

        // A job that got lost is found.
        DB::table('integration_orders')->update(['tell_state' => 'waiting', 'tell_attempts' => 2, 'tell_next_at' => now()->subHour()]);
        $before = Queue::pushed(TellShop::class)->count();
        $this->artisan('shops:poll');
        $this->artisan('shops:poll');
        $this->assertSame($before + 1, Queue::pushed(TellShop::class)->count());
    }

    public function test_an_order_cancelled_after_booking_leads_to_a_request(): void
    {
        $this->woo();
        $shop = $this->connect();
        $this->order();
        $this->round($shop);
        $this->orders[13]['status'] = 'cancelled';
        $this->round($shop);
        $this->round($shop);
        $this->in($this->tenant, fn () => $this->assertSame(['cancellation'], ShipmentRequest::query()->pluck('kind')->all()));
        $this->assertStringContainsString('asked for the cancellation', $this->row()->reason);
    }

    public function test_connecting_checks_the_credentials_and_says_what_is_wrong(): void
    {
        $this->woo();
        $this->signIn($this->tenant, $this->user)->post($this->url($this->tenant, '/merchant/shops'), $this->form(['secret' => 'cs_wrong']))->assertSessionHas('error', fn ($e) => str_contains($e, 'Consumer secret is invalid.'));
        $shop = $this->in($this->tenant, fn () => Integration::query()->sole());
        $this->assertFalse($shop->is_active);
        $page = $this->url($this->tenant, "/merchant/shops/{$shop->ulid}");
        $this->put($page, $this->form(['store_url' => 'https://93.184.216.35', 'secret' => '']))->assertSessionHas('error', 'Enter the secrets again, because the address has changed.');
        $this->put($page, $this->form())->assertSessionHas('status');
        $this->assertTrue($this->in($this->tenant, fn () => $shop->refresh())->is_active);
        $hooks = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/webhooks'));
        $this->assertSame(['order.created', 'order.updated'], $hooks->map(fn ($p) => $p[0]['topic'])->values()->all());
        $this->put($page, $this->form(['secret' => '']))->assertSessionHas('status');
        $this->assertCount(2, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/webhooks')), 'No second pair of webhooks.');
        $this->post($this->url($this->tenant, '/merchant/shops'), $this->form(['name' => 'Again']))->assertSessionHas('error', 'This shop is already in your list.');
        foreach (['http://93.184.216.34', 'https://127.0.0.1', 'https://169.254.169.254', 'https://10.0.0.1'] as $bad) {
            $this->post($this->url($this->tenant, '/merchant/shops'), $this->form(['name' => 'Inside', 'store_url' => $bad]))->assertSessionHas('error');
        }
        $this->in($this->tenant, fn () => $this->assertSame(1, Integration::query()->count()));

        $this->delete($page)->assertRedirect();
        $this->hook($this->in($this->tenant, fn () => $shop->refresh()), 13, 'x')->assertNotFound();
        $this->in($this->tenant, fn () => $this->assertSame([[], false], [$shop->credentials, $shop->user->is_active]));
    }

    public function test_shops_belong_to_one_merchant_and_need_the_right_and_the_plan(): void
    {
        $this->woo();
        $shop = $this->connect();
        $this->order();
        $this->round($shop);
        $page = "/merchant/shops/{$shop->ulid}";
        $others = $this->portalUser($this->tenant, $this->merchant($this->tenant, ['business_name' => 'Other']), name: 'Someone Else');
        $this->in($this->tenant, fn () => $others->refresh());
        $beta = $this->tenant('beta');
        $foreign = $this->portalUser($beta, $this->merchant($beta), name: 'Foreign Person');
        $this->in($beta, fn () => $foreign->refresh());
        foreach ([[$this->tenant, $others], [$beta, $foreign]] as [$t, $who]) {
            $this->signIn($t, $who)->get($this->url($t, '/merchant/shops'))->assertOk()->assertDontSee('Main shop');
            foreach (['', '/settings', '/log', "/orders/{$this->row()->ulid}"] as $more) {
                $this->get($this->url($t, $page.$more))->assertNotFound();
            }
            $this->post($this->url($t, "{$page}/orders"), ['do' => 'book', 'orders' => [$this->row()->ulid]])->assertNotFound();
            $this->delete($this->url($t, $page))->assertNotFound();
        }

        DB::table('plan_features')->where('feature_key', 'ecommerce')->update(['value' => 0]);
        $this->signIn($this->tenant, $this->user)->get($this->url($this->tenant, '/merchant/shops'))->assertOk()->assertDontSee('id="add"', false);
        $this->post($this->url($this->tenant, '/merchant/shops'), $this->form(['store_url' => 'https://93.184.216.40']))->assertSessionHas('error');
    }

    public function test_an_own_website_sends_orders_by_the_api(): void
    {
        $this->key($this->tenant, $this->merchant);
        $order = ['id' => 'A-1', 'number' => 'WEB-1', 'receiver' => ['name' => 'Rafiq', 'phone' => '+92 300 5550101', 'line1' => '12 Mall Road', 'city' => 'Karachi'], 'items' => [['name' => 'Blue cup', 'quantity' => 2]], 'cod_amount' => 1500, 'weight' => '0.8'];
        $this->api($this->tenant, 'POST', '/orders', $order)->assertStatus(422);
        $this->connect(['provider' => 'custom']);
        $this->api($this->tenant, 'POST', '/orders', [...$order, 'cod' => 5])->assertStatus(422);
        $id = $this->api($this->tenant, 'POST', '/orders', $order)->assertCreated()->assertJsonPath('data.state', 'booked')->json('data.id');
        $this->api($this->tenant, 'POST', '/orders', $order)->assertCreated()->assertJsonPath('data.id', $id);
        $number = $this->api($this->tenant, 'GET', "/orders/{$id}")->assertOk()->json('data.shipment');
        $this->in($this->tenant, fn () => $this->assertSame([$number, '1500.0000', 'WEB-1'], [($s = Shipment::query()->sole())->tracking_no, $s->cod_amount, $s->order_ref]));

        // What is missing is a reason to wait, not to refuse.
        $poor = $this->api($this->tenant, 'POST', '/orders', ['id' => 'A-2', 'receiver' => ['name' => 'Rafiq']])->assertCreated()->assertJsonPath('data.state', 'problem')->json('data');
        $this->assertNotNull($poor['reason']);
        $this->api($this->tenant, 'POST', "/orders/{$poor['id']}/cancel")->assertOk()->assertJsonPath('data.state', 'gone');
        $this->api($this->tenant, 'POST', "/orders/{$id}/cancel")->assertOk();
        $this->in($this->tenant, fn () => $this->assertSame(1, ShipmentRequest::query()->count()));

        $this->key($this->tenant, $this->merchant($this->tenant, ['business_name' => 'Other']));
        $this->api($this->tenant, 'GET', "/orders/{$id}")->assertNotFound();
        $this->key($this->tenant, $this->merchant, ['shipments.read']);
        $this->api($this->tenant, 'GET', "/orders/{$id}")->assertForbidden();
    }

    public function test_opencart_signs_both_ways(): void
    {
        $this->signIn($this->tenant, $this->user)->post($this->url($this->tenant, '/merchant/shops'), $this->form(['provider' => 'opencart', 'statuses' => 'Pending', 'cod' => 'cod.cod', 'delivered' => 'Complete']))->assertSessionHas('status');
        $shop = $this->in($this->tenant, fn () => Integration::query()->sole());
        $this->assertFalse($shop->is_active, 'Not before the extension answers.');
        $secret = $shop->credentials['secret'];
        $row = ['external_id' => '1', 'number' => '1', 'status' => 'Pending', 'ordered_at' => '2026-12-25T20:30:58+00:00', 'currency' => 'PKR', 'total' => 29400, 'method' => 'cod.cod', 'cancelled' => false, 'weight' => 0.146, 'note' => null, 'items' => [['name' => 'HTC Touch HD', 'quantity' => 1]],
            'receiver' => ['name' => "Hina O'Brien & Co", 'company' => null, 'phone' => '+92 300 5550103', 'email' => 'hina@example.com', 'line1' => '7 Clifton Block 2', 'line2' => null, 'city' => 'Karachi', 'state' => null, 'postal_code' => '75600', 'country' => 'PK']];
        Http::fake(function (Request $r) use ($secret, $row) {
            preg_match('/^t=(\d+),v1=(\w+)$/', $r->header('X-Courier-Signature')[0], $m);
            $this->assertSame(hash_hmac('sha256', $m[1].'.'.$r->body(), $secret), $m[2]);

            return Http::response(match ($r['action']) {
                'ping' => ['name' => 'Your Store'], 'orders' => ['orders' => [$row]], 'note' => ['done' => true]
            });
        });
        $this->post($this->url($this->tenant, "/merchant/shops/{$shop->ulid}/check"))->assertSessionHas('status', 'Connected with Your Store.');
        $body = '{"order_id":1}';
        $send = fn (int $time) => $this->call('POST', $this->url($this->tenant, "/hooks/shops/{$shop->ulid}"), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_COURIER_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret)], content: $body);
        $send(now()->timestamp - 900)->assertForbidden();
        $send(now()->timestamp)->assertNoContent();
        $this->assertSame(['29400.0000', '0.146', "Hina O'Brien & Co"], [($s = $this->row(1)->shipment)->cod_amount, $s->actual_weight, $s->receiver_name]);

        $file = $this->signIn($this->tenant, $this->user)->get($this->url($this->tenant, '/merchant/shops/opencart-extension'))->assertOk()->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file));
        $this->assertIsArray(json_decode($zip->getFromName('install.json'), true));
        $this->assertNotFalse($zip->getFromName('catalog/controller/api/courier.php'));
    }

    /** Made with oauthlib 3, another implementation of RFC 5849. */
    public function test_magento_requests_are_signed_as_oauth_demands(): void
    {
        $query = ['searchCriteria' => ['filter_groups' => [['filters' => [['field' => 'updated_at', 'value' => '2026-12-01 10:00:00', 'condition_type' => 'gteq']]]], 'pageSize' => 50, 'currentPage' => 10]];
        $header = Magento::authorization('GET', 'https://magento.example/shop/rest/V1/orders', $query, ['consumer_key' => 'ck1', 'consumer_secret' => 'se c&ret/1', 'token' => 'tk+2', 'token_secret' => 'ts=2'], 'nonce1', 1780000000);
        $this->assertStringContainsString('oauth_signature="'.rawurlencode('RCf3khWMQt2rMW/FB3O4zl029zhgVKi85z0FFMEdboo=').'"', $header);
    }

    public function test_old_logs_and_addresses_are_deleted_but_never_what_prevents_a_second_booking(): void
    {
        $this->woo();
        $shop = $this->connect();
        $this->order();
        $this->round($shop);
        $this->travel(91)->days();
        $this->artisan('data:prune')->assertOk();
        $this->artisan('shops:prune')->assertOk();
        $this->assertSame(0, DB::table('integration_logs')->count());
        $this->assertNull($this->row()->data);
        $this->round($shop);
        $this->in($this->tenant, fn () => $this->assertSame(1, Shipment::query()->count()));
    }
}
