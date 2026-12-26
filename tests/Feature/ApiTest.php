<?php

namespace Tests\Feature;

use App\Modules\Api\ApiKeys;
use App\Modules\Api\Http\ApiAccess;
use App\Modules\Api\Http\Idempotent;
use App\Modules\Api\Http\RequireScope;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\CashDesk;
use App\Modules\Finance\Invoicing;
use App\Modules\Finance\Settlements;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\MerchantRequests;
use App\Modules\Merchants\Models\Address;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Api;
use Tests\Support\Finance;
use Tests\TestCase;

class ApiTest extends TestCase
{
    use Api, Finance, RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private Merchant $merchant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->branch = $this->branch($this->tenant, 'LHE');
        $this->branch($this->tenant, 'KHI', 'Karachi');
        $this->rates($this->tenant);
        $this->merchant = $this->merchant($this->tenant, ['billing_type' => 'account']);
    }

    /** What the documentation shows as the smallest booking, with numbers as programs write them. */
    private function booking(array $more = []): array
    {
        return ['service' => 'std', 'order_ref' => 'ORDER-1', 'receiver' => ['name' => 'Rafiq', 'phone' => '+92 300 5550101', 'line1' => '12 Mall Road', 'city' => 'Karachi'], 'pieces' => [['weight' => 2.2, 'contents' => 'Books']], 'cod_amount' => 3000, ...$more];
    }

    public function test_a_shipment_from_booking_to_proof_and_invoice(): void
    {
        $t = $this->tenant;
        $this->key($t, $this->merchant);
        $this->api($t, 'GET', '/me')->assertOk()->assertJsonPath('data.merchant.code', $this->merchant->code);
        $this->api($t, 'GET', '/services')->assertOk()->assertJsonFragment(['code' => 'STD']);
        $this->assertSame(['KHI'], $this->api($t, 'GET', '/branches?city=Karachi')->assertOk()->json('data.*.code'));

        $rate = $this->api($t, 'POST', '/rates', ['service' => 'STD', 'sender' => ['city' => 'Lahore'], 'receiver' => ['city' => 'Karachi'], 'pieces' => [['weight' => 2.2]], 'cod_amount' => 3000])->assertOk()->json('data.0');
        $made = $this->api($t, 'POST', '/shipments', $this->booking())->assertCreated();
        $made->assertJsonPath('data.source', 'api')->assertJsonPath('data.cash_on_delivery', ['amount' => '3000.0000', 'currency' => 'PKR'])->assertJsonPath('data.payment_method', 'account')->assertJsonPath('data.receiver.country', 'PK');
        $this->assertSame($rate['total'], $made->json('data.total'), 'The price asked for is the price charged.');
        $this->assertSame('494.4500', $rate['total']['amount']);
        $number = $made->json('data.number');

        $this->assertSame([$number], $this->api($t, 'GET', '/shipments?order_ref=ORDER-1')->json('data.*.number'));
        $this->assertStringStartsWith('%PDF', $this->api($t, 'GET', "/shipments/{$number}/label")->assertOk()->getContent());
        $this->api($t, 'GET', "/shipments/{$number}/label?format=html")->assertOk()->assertSee($number);
        $this->api($t, 'GET', "/shipments/{$number}/proof")->assertNotFound();

        $shipment = $this->in($t, fn () => Shipment::query()->where('tracking_no', $number)->sole());
        $rider = $this->rider($t, $this->branch);
        $this->scanIn($t, $this->branch, $shipment);
        $this->in($t, fn () => DB::table('shipments')->where('id', $shipment->id)->update(['destination_branch_id' => $this->branch->id]));
        $this->sendOut($t, $rider, $shipment->refresh());
        $this->handOver($t, $shipment, ['collected' => '3000']);

        $tracking = $this->api($t, 'GET', "/shipments/{$number}/tracking")->assertOk()->assertJsonPath('data.status', 'delivered')->assertJsonPath('data.status_group', 'delivered');
        $this->assertContains('out_for_delivery', $tracking->json('data.events.*.status'));
        $this->api($t, 'GET', "/shipments/{$number}/proof")->assertOk()->assertJsonPath('data.recipient', 'Rafiq Receiver');
        $this->assertStringStartsWith('%PDF', $this->api($t, 'GET', "/shipments/{$number}/proof/pdf")->assertOk()->getContent());
        $this->assertSame([$number], $this->api($t, 'GET', '/cod-collections?settled=false')->assertOk()->json('data.*.shipment'));
        $this->assertNotEmpty($this->api($t, 'GET', '/statement')->assertOk()->json('data.entries'));

        $transfer = $this->handIn($t, $rider, $this->branch);
        $this->in($t, function () use ($t, $transfer) {
            app(CashDesk::class)->count($this->owner($t), $transfer, $transfer->amount);
            app(Invoicing::class)->issue($this->merchant, 'PKR', $this->owner($t));
        });
        $settlement = $this->in($t, fn () => app(Settlements::class)->prepare($this->staff($t, 'accountant', 'Farah'), $this->merchant, 'PKR', [], $this->id()));
        $this->assertSame([], $this->api($t, 'GET', '/settlements')->assertOk()->json('data'), 'A draft is internal work.');
        $this->in($t, fn () => app(Settlements::class)->approve($this->staff($t, 'finance_manager', 'Imran'), $settlement->fresh()));
        $this->assertSame([$settlement->ulid], $this->api($t, 'GET', '/settlements')->json('data.*.id'));
        $this->api($t, 'GET', "/settlements/{$settlement->ulid}")->assertOk()->assertJsonPath('data.items.0.reference', $number);
        $this->assertSame([], $this->api($t, 'GET', '/cod-collections?settled=false')->json('data'));
        $invoice = $this->api($t, 'GET', '/invoices')->assertOk()->assertJsonPath('data.0.total.amount', '494.4500')->json('data.0.id');
        $this->api($t, 'GET', "/invoices/{$invoice}")->assertOk()->assertJsonPath('data.items.0.shipment', $number);
        $this->assertStringStartsWith('%PDF', $this->api($t, 'GET', "/invoices/{$invoice}/pdf")->assertOk()->getContent());
        $this->assertBooksRight($t);
    }

    public function test_a_repeated_write_is_answered_the_same_and_runs_once(): void
    {
        $t = $this->tenant;
        $this->key($t, $this->merchant);
        $this->api($t, 'POST', '/shipments', $this->booking(), ['Idempotency-Key' => ''])->assertStatus(400)->assertJsonPath('code', 'idempotency_key_missing');
        $first = $this->api($t, 'POST', '/shipments', $this->booking(), ['Idempotency-Key' => 'one'])->assertCreated();
        $again = $this->api($t, 'POST', '/shipments', $this->booking(), ['Idempotency-Key' => 'one'])->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->getContent(), $again->getContent());
        $this->api($t, 'POST', '/shipments', $this->booking(['cod_amount' => 1]), ['Idempotency-Key' => 'one'])->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
        $this->api($t, 'POST', '/shipments', $this->booking(), ['Idempotency-Key' => 'ONE'])->assertCreated();

        // A refusal, when repeated, still says why.
        $no = $this->api($t, 'POST', '/shipments', $this->booking(['receiver' => null]), ['Idempotency-Key' => 'two'])->assertUnprocessable()->assertJsonPath('code', 'invalid');
        $repeated = $this->api($t, 'POST', '/shipments', $this->booking(['receiver' => null]), ['Idempotency-Key' => 'two'])->assertUnprocessable()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame([$no->json('code'), $no->json('message'), $no->json('errors')], [$repeated->json('code'), $repeated->json('message'), $repeated->json('errors')]);

        // A program of another merchant may use the same words.
        $this->key($t, $this->merchant($t, ['business_name' => 'Other', 'billing_type' => 'account']));
        $this->api($t, 'POST', '/shipments', $this->booking(), ['Idempotency-Key' => 'one'])->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $this->in($t, fn () => $this->assertSame(3, Shipment::query()->count()));

        // The process that began died; after a while the next one takes over.
        $row = DB::table('idempotency_keys')->where('key', 'one')->orderByDesc('id')->first();
        DB::table('idempotency_keys')->where('id', $row->id)->update(['status' => null, 'response' => null, 'started_at' => now()->subMinutes(3)]);
        $this->api($t, 'POST', '/shipments', $this->booking(), ['Idempotency-Key' => 'one'])->assertCreated();
        $this->in($t, fn () => $this->assertSame(3, Shipment::query()->count(), 'The first one had booked before it died.'));

        $this->travel(25)->hours();
        $this->artisan('api:prune')->assertSuccessful();
        $this->assertSame(0, DB::table('idempotency_keys')->count());
    }

    public function test_many_at_once_are_booked_together_or_not_at_all(): void
    {
        $t = $this->tenant;
        $this->key($t, $this->merchant);
        $bad = $this->booking(['receiver' => ['name' => 'X']]);
        $this->api($t, 'POST', '/shipments/bulk', ['shipments' => [$this->booking(), $bad, $this->booking(['service' => 'NO'])]])->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['shipments.1.receiver.city', 'shipments.2.service']]);
        $this->in($t, fn () => $this->assertSame(0, Shipment::query()->count()));
        $made = $this->api($t, 'POST', '/shipments/bulk', ['shipments' => array_map(fn ($i) => $this->booking(['order_ref' => "B{$i}"]), range(1, 30))])->assertCreated();
        $this->assertSame(array_map(fn ($i) => "B{$i}", range(1, 30)), $made->json('data.*.order_ref'), 'In the order they were sent.');
        $this->api($t, 'POST', '/shipments/bulk', ['shipments' => array_fill(0, 101, [])])->assertUnprocessable();

        // Pages keep their place while new shipments arrive.
        $page = $this->api($t, 'GET', '/shipments?limit=20')->assertOk();
        $this->api($t, 'POST', '/shipments', $this->booking())->assertCreated();
        $next = $this->api($t, 'GET', '/shipments?limit=20&cursor='.$page->json('next_cursor'))->assertJsonPath('next_cursor', null);
        $this->assertCount(30, array_unique([...$page->json('data.*.number'), ...$next->json('data.*.number')]));
        $this->api($t, 'GET', '/shipments?limit=500')->assertUnprocessable();
    }

    public function test_mistakes_get_an_answer_a_program_can_use(): void
    {
        $t = $this->tenant;
        $this->key($t, $this->merchant);
        $wrong = $this->api($t, 'POST', '/shipments', $this->booking(['cod_ammount' => 5]))->assertUnprocessable()->assertJsonPath('code', 'invalid');
        $this->assertSame(['cod_ammount'], array_keys($wrong->json('errors')));
        $this->assertSame($wrong->headers->get('X-Request-Id'), $wrong->json('request_id'));
        $this->api($t, 'POST', '/shipments', $this->booking(['pieces' => [['weight' => '-1']]]))->assertUnprocessable()->assertJsonStructure(['errors' => ['pieces.0.weight']]);
        $this->api($t, 'POST', '/shipments', $this->booking(['pieces' => 'x', 'receiver' => 5]))->assertUnprocessable();
        $this->api($t, 'POST', '/shipments', $this->booking(['address' => 'nowhere']))->assertUnprocessable()->assertJsonPath('code', 'not_possible');
        $this->api($t, 'POST', '/rates', ['sender' => ['city' => 'Lahore'], 'receiver' => ['city' => 'Paris', 'country' => 'FR'], 'pieces' => [['weight' => 1]]])->assertUnprocessable()->assertJsonPath('code', 'not_possible');
        $this->api($t, 'GET', '/shipments/NOTHING')->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->api($t, 'GET', '/no/such/address')->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->api($t, 'GET', '/shipments?cursor=rubbish')->assertOk();
    }

    public function test_requests_wait_for_the_company(): void
    {
        $t = $this->tenant;
        Notification::fake();
        $this->key($t, $this->merchant);
        $place = $this->in($t, fn () => Address::create(['merchant_id' => $this->merchant->id, 'kind' => 'store', 'label' => 'Shop', 'is_default' => true, 'name' => 'Ayesha', 'phone' => '+92 300 1', 'line1' => 'Liberty', 'city' => 'Lahore', 'country' => 'PK']));
        $this->assertSame([$place->ulid], $this->api($t, 'GET', '/addresses')->assertOk()->json('data.*.id'));
        $number = $this->api($t, 'POST', '/shipments', $this->booking())->assertJsonPath('data.sender.line1', 'Liberty')->json('data.number');
        $pickup = $this->api($t, 'POST', '/pickups', ['date' => now($t->timezone)->toDateString(), 'window' => Shipment::PICKUP_WINDOWS[0], 'shipments' => [$number]])->assertCreated()->assertJsonPath('data.shipments', [$number])->assertJsonPath('data.parcels', 1);
        $this->api($t, 'GET', '/requests/'.$pickup->json('data.id'))->assertOk()->assertJsonPath('data.status', 'open');
        $this->api($t, 'POST', '/pickups', ['date' => '2020-01-01'])->assertUnprocessable();

        $cancel = $this->api($t, 'POST', "/shipments/{$number}/cancel", ['reason' => 'Sold out'])->assertStatus(202)->json('data.id');
        $this->in($t, fn () => app(MerchantRequests::class)->accept($this->owner($t), ShipmentRequest::query()->where('ulid', $cancel)->sole(), null));
        $this->api($t, 'GET', "/requests/{$cancel}")->assertJsonPath('data.status', 'done');
        $this->api($t, 'GET', "/shipments/{$number}")->assertJsonPath('data.status', 'cancelled');
        $this->in($t, fn () => $this->assertNull($this->serviceUser()->routeNotificationForMail()));
    }

    public function test_nobody_sees_what_belongs_to_others(): void
    {
        $t = $this->tenant;
        $other = $this->tenant('beta');
        $this->rates($other);
        $this->branch($other, 'LHE');
        $theirs = $this->merchant($other, ['billing_type' => 'account']);
        $this->key($other, $theirs);
        $far = $this->api($other, 'POST', '/shipments', $this->booking())->assertCreated()->json('data.number');
        $foreign = $this->token;

        $second = $this->merchant($t, ['business_name' => 'Second', 'billing_type' => 'account']);
        $this->key($t, $second);
        $near = $this->api($t, 'POST', '/shipments', $this->booking())->json('data.number');
        $request = $this->api($t, 'POST', "/shipments/{$near}/cancel")->json('data.id');
        $invoice = $this->in($t, function () use ($t, $second, $near) {
            $this->scanIn($t, $this->branch, Shipment::query()->where('tracking_no', $near)->sole());

            return app(Invoicing::class)->issue($second, 'PKR', $this->owner($t))->ulid;
        });

        $this->key($t, $this->merchant);
        $this->assertSame([], $this->api($t, 'GET', '/shipments')->json('data'));
        $this->assertSame([], $this->api($t, 'GET', '/invoices')->json('data'));

        foreach ([$far, $near] as $number) {
            foreach (['', '/tracking', '/label', '/proof', '/proof/pdf'] as $part) {
                $this->api($t, 'GET', "/shipments/{$number}{$part}")->assertNotFound();
            }
            $this->api($t, 'POST', "/shipments/{$number}/cancel")->assertNotFound();
            $this->api($t, 'POST', '/pickups', ['shipments' => [$number]])->assertUnprocessable();
        }
        $this->api($t, 'GET', "/requests/{$request}")->assertNotFound();
        $this->api($t, 'GET', "/invoices/{$invoice}")->assertNotFound();
        $this->api($t, 'GET', "/invoices/{$invoice}/pdf")->assertNotFound();

        // A key opens one company only.
        $this->token = $foreign;
        $this->api($t, 'GET', '/me')->assertUnauthorized();
        $this->api($other, 'GET', '/me')->assertOk();
    }

    public function test_a_key_opens_only_what_it_may_and_only_while_it_may(): void
    {
        $t = $this->tenant;
        $key = $this->key($t, $this->merchant, ['shipments.read'], now()->addDay());
        $this->api($t, 'GET', '/shipments')->assertOk();
        foreach ([['POST', '/shipments'], ['POST', '/shipments/bulk'], ['POST', '/pickups'], ['POST', '/rates'], ['GET', '/services'], ['GET', '/statement'], ['GET', '/invoices'], ['GET', '/settlements'], ['GET', '/cod-collections']] as [$method, $path]) {
            $this->api($t, $method, $path)->assertForbidden()->assertJsonPath('code', 'missing_scope');
        }

        // The account behind it is no person: it cannot sign in and is not in the team.
        $user = $this->serviceUser();
        $admin = $this->portalUser($t, $this->merchant);
        $this->signIn($t, $admin)->call_('get', $this->url($t, '/merchant/team'))->assertOk()->assertDontSee('API: Shop');
        $this->call_('put', $this->url($t, "/merchant/team/{$user->ulid}"), ['name' => 'X', 'role' => 'merchant_admin'])->assertNotFound();
        $this->assertNotSame($this->token, $key->key_hash);
        $this->assertArrayNotHasKey('key_hash', $key->toArray());

        $this->in($t, fn () => $this->merchant->fresh()->update(['status' => 'suspended']));
        $this->api($t, 'GET', '/shipments')->assertForbidden()->assertJsonPath('code', 'account_closed');
        $this->in($t, fn () => $this->merchant->fresh()->update(['status' => 'active']));
        $this->travel(2)->days();
        $this->api($t, 'GET', '/shipments')->assertUnauthorized();
        $this->travelBack();
        $this->api($t, 'GET', '/shipments')->assertOk();
        $this->in($t, fn () => app(ApiKeys::class)->revoke($key));
        $this->api($t, 'GET', '/shipments')->assertUnauthorized();
        $this->token = '';
        $this->api($t, 'GET', '/shipments')->assertUnauthorized();
    }

    public function test_requests_are_limited_counted_and_logged_without_their_content(): void
    {
        $t = $this->tenant;
        $this->key($t, $this->merchant);
        $this->api($t, 'POST', '/shipments', $this->booking())->assertCreated()->assertHeader('X-RateLimit-Remaining', (string) (ApiAccess::PER_MINUTE - 1));
        $this->api($t, 'GET', '/shipments/SECRET-NUMBER')->assertNotFound();
        $log = DB::table('api_request_logs')->orderBy('id')->get();
        $this->assertSame([['/shipments', 201, null], ['/shipments/{number}', 404, 'not_found']], $log->map(fn ($l) => [$l->route, $l->status, $l->code])->all());
        $this->assertStringNotContainsString('Rafiq', $log->toJson());

        for ($i = 2; $i < ApiAccess::PER_MINUTE; $i++) {
            $this->api($t, 'GET', '/me')->assertOk();
        }
        $this->assertGreaterThan(0, (int) $this->api($t, 'GET', '/me')->assertTooManyRequests()->headers->get('Retry-After'));
        $this->travel(61)->seconds();
        $this->api($t, 'GET', '/me')->assertOk();

        // The plan's allowance for the month.
        $this->assertSame(ApiAccess::PER_MINUTE + 1, (int) DB::table('usage_counters')->where('feature', 'api_requests')->value('used'));
        $this->context()->runAsPlatform(fn () => DB::table('plan_features')->where('feature_key', 'api_requests')->update(['value' => ApiAccess::PER_MINUTE + 1]));
        $this->api($t, 'GET', '/me')->assertTooManyRequests()->assertJsonPath('code', 'monthly_limit');

        $this->travel(31)->days();
        $this->artisan('data:prune')->assertSuccessful();
        $this->assertSame(0, DB::table('api_request_logs')->count());
    }

    /** Every address of the API is described, with the scope it asks for, and nothing else is. */
    public function test_the_description_matches_the_routes(): void
    {
        $described = [];
        foreach ((require app_path('Modules/Api/openapi.php'))('https://x.example', 'X')['paths'] as $path => $methods) {
            foreach ($methods as $method => $operation) {
                $described[strtoupper($method).' '.$path] = [$operation['x-scope'] ?? null, collect($operation['parameters'] ?? [])->contains('name', 'Idempotency-Key')];
            }
        }
        $real = [];
        foreach ($this->app['router']->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/v1') && $route->getName() !== 'api.missing') {
                $scope = collect($route->gatherMiddleware())->first(fn ($m) => is_string($m) && str_starts_with($m, RequireScope::class));
                $real[$route->methods()[0].' '.substr($route->uri(), 6)] = [$scope ? substr($scope, strlen(RequireScope::class) + 1) : null, in_array(Idempotent::class, $route->gatherMiddleware(), true)];
            }
        }
        ksort($described);
        ksort($real);
        $this->assertSame($real, $described);
    }

    private function serviceUser(): User
    {
        return $this->in($this->tenant, fn () => User::query()->where('is_service', true)->latest('id')->firstOrFail());
    }
}
