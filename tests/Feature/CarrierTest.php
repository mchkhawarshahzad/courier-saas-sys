<?php

namespace Tests\Feature;

use App\Modules\Api\ApiKeys;
use App\Modules\Api\Models\ApiKey;
use App\Modules\Carriers\CarrierAdapter;
use App\Modules\Carriers\CarrierError;
use App\Modules\Carriers\Models\CarrierAccount;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as Incoming;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Finance;
use Tests\TestCase;

/** One company hands parcels to another on this platform: the second one's real API answers. */
class CarrierTest extends TestCase
{
    use Finance, RefreshDatabase;

    private Tenant $we;

    private Tenant $partner;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        [$this->we, $this->partner] = [$this->tenant('alpha'), $this->tenant('beta')];
        $this->branch($this->partner, 'LHE');
        $this->branch($this->partner, 'KHI', 'Karachi');
        $this->rates($this->partner);
        $us = $this->merchant($this->partner, ['business_name' => 'Alpha Couriers', 'billing_type' => 'account']);
        $this->key = $this->in($this->partner, fn () => app(ApiKeys::class)->create($this->owner($this->partner), $us, 'Alpha', array_keys(ApiKey::SCOPES), null)[1]);

    }

    private function partnerAnswers(): void
    {
        Http::fake(['https://93.184.216.34/*' => function (Request $r) {
            $inner = Incoming::create(str_replace('https://93.184.216.34', 'http://beta.courier.test', $r->url()), $r->method(), server: ['HTTP_AUTHORIZATION' => $r->header('Authorization')[0], 'HTTP_IDEMPOTENCY_KEY' => $r->header('Idempotency-Key')[0], 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $r->body());
            $context = $this->context();
            $was = $context->tenant();
            app('auth')->forgetGuards();
            app()->forgetScopedInstances();
            $answer = app(Kernel::class)->handle($inner);
            $body = $answer->getContent();
            $was ? $this->context()->enter($was) : null;

            return Http::response($body, $answer->getStatusCode(), ['Content-Type' => $answer->headers->get('Content-Type')]);
        }]);
    }

    private function account(): CarrierAccount
    {
        return $this->in($this->we, fn () => CarrierAccount::create(['carrier' => 'partner', 'name' => 'Beta', 'credentials' => ['address' => 'https://93.184.216.34', 'key' => $this->key]]));
    }

    public function test_a_partner_prices_books_labels_tracks_and_cancels(): void
    {
        $this->partnerAnswers();
        $account = $this->account();
        $use = fn ($do) => $this->in($this->we, fn () => $do($account->adapter()));
        $place = ['name' => 'Rafiq', 'phone' => '+92 300 5550101', 'line1' => '12 Mall Road', 'city' => 'Karachi', 'country' => 'PK'];
        $parcel = ['sender' => ['city' => 'Lahore', 'country' => 'PK'], 'receiver' => ['city' => 'Karachi', 'country' => 'PK'], 'pieces' => [['weight' => '2']]];
        $this->assertSame('Alpha Couriers', $use(fn ($a) => $a->check($account)));
        $rates = $use(fn ($a) => $a->rates($account, $parcel));
        $this->assertContains('STD', array_column($rates, 'service'));
        $this->assertSame('PKR', $rates[0]['currency']);

        $booking = ['service' => 'STD', 'order_ref' => 'OUR-1', 'receiver' => $place, 'pieces' => [['weight' => '2']], 'cod_amount' => '900'];
        $first = $use(fn ($a) => $a->book($account, $booking, 'our-shipment-1'));
        $this->assertSame($first, $use(fn ($a) => $a->book($account, $booking, 'our-shipment-1')), 'Asked twice, booked once.');
        $this->in($this->partner, fn () => $this->assertSame([$first['number'], '900.0000'], [($s = Shipment::query()->sole())->tracking_no, $s->cod_amount]));
        $this->assertStringStartsWith('%PDF', $use(fn ($a) => $a->label($account, $first['number'])));
        $this->assertSame('booked', $use(fn ($a) => $a->track($account, $first['number']))['group']);
        $this->assertSame('open', $use(fn ($a) => $a->cancel($account, $first['number'], 'Not needed', 'cancel-1')));
        $this->in($this->we, fn () => $this->assertSame(0, Shipment::query()->count(), 'Nothing of it is ours yet.'));

        try {
            $use(fn ($a) => $a->book($account, ['service' => 'NONE'] + $booking, 'other'));
            $this->fail('Refused by the partner, but reported as booked.');
        } catch (CarrierError $e) {
            $this->assertStringContainsString('422', $e->getMessage());
        }
    }

    public function test_an_account_works_only_after_the_carrier_has_said_yes(): void
    {
        Http::fake(fn (Request $r) => $r->header('Authorization') === ["Bearer {$this->key}"] ? Http::response(['data' => ['merchant' => ['name' => 'Alpha Couriers']]]) : Http::response(['message' => 'The key is not valid.'], 401));
        $this->signIn($this->we, $this->owner($this->we))->post($this->url($this->we, '/app/carriers'), ['carrier' => 'partner', 'name' => 'Beta', 'address' => 'https://93.184.216.34', 'key' => 'wrong'])->assertSessionHas('error', fn ($e) => str_contains($e, '401'));
        $account = $this->in($this->we, fn () => CarrierAccount::query()->sole());
        $url = $this->url($this->we, "/app/carriers/{$account->ulid}");
        $this->post("{$url}/active", ['active' => 1])->assertSessionHas('error', 'Check the connection first.');
        $this->put($url, ['name' => 'Beta', 'address' => 'https://93.184.216.99', 'key' => ''])->assertSessionHas('error');
        $this->put($url, ['name' => 'Beta', 'address' => 'https://93.184.216.34', 'key' => $this->key])->assertSessionHas('status');
        $this->post("{$url}/active", ['active' => 1])->assertSessionHas('status');
        $this->assertTrue($this->in($this->we, fn () => $account->refresh())->is_active);
        $this->get($this->url($this->we, '/app/carriers'))->assertOk()->assertSee('Alpha Couriers')->assertDontSee($this->key);
        $this->assertStringNotContainsString($this->key, DB::table('carrier_accounts')->value('credentials'));

        $this->signIn($this->partner, $this->owner($this->partner))->post($this->url($this->partner, "/app/carriers/{$account->ulid}/check"))->assertNotFound();
        $this->signIn($this->we, $this->staff($this->we, 'cashier'))->get($this->url($this->we, '/app/carriers'))->assertForbidden();
    }

    /** A new carrier is one class, and it never invents what it cannot do. */
    public function test_a_carrier_refuses_what_it_does_not_offer(): void
    {
        $small = new class extends CarrierAdapter
        {
            public const LABEL = 'Small';

            public function check(CarrierAccount $account): string
            {
                return 'x';
            }
        };
        $account = new CarrierAccount;

        foreach ([fn () => $small->rates($account, []), fn () => $small->book($account, [], 'k'), fn () => $small->label($account, '1'), fn () => $small->track($account, '1'), fn () => $small->cancel($account, '1', '', 'k'), fn () => $small->pickup($account, [], 'k')] as $call) {
            try {
                $call();
                $this->fail('It answered.');
            } catch (CarrierError $e) {
                $this->assertStringContainsString('does not offer this', $e->getMessage());
            }
        }
    }
}
