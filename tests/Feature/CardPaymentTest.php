<?php

namespace Tests\Feature;

use App\Core\Money\Money;
use App\Core\Settings\PlatformSettings;
use App\Modules\Billing\Cards;
use App\Modules\Billing\Gateways\Stripe;
use App\Modules\Billing\Models\BillingProfile;
use App\Modules\Billing\Models\PaymentAttempt;
use App\Modules\Billing\Models\PaymentGateway;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\PlatformPayment;
use App\Modules\Billing\Models\PlatformRefund;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Refunds;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Our side of Stripe, against answers in the shape of its published API. */
class CardPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-01 10:00:00');
        $this->platformReady();
        Http::preventStrayRequests();
        $this->tenant = $this->tenant('alpha', 'Starter');
        $this->context()->enterPlatform();
        PaymentGateway::create(['gateway' => 'stripe', 'credentials' => ['secret_key' => 'sk_test_1', 'webhook_secret' => self::SECRET], 'account_name' => 'Swiftroute', 'is_test' => true, 'is_active' => true, 'checked_at' => now()]);
    }

    private function invoice(): PlatformInvoice
    {
        return PlatformInvoice::query()->with(['lines', 'payments'])->where('tenant_id', $this->tenant->id)->latest('id')->firstOrFail();
    }

    private function intent(array $change = []): array
    {
        return [
            'id' => 'pi_1', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 4900, 'amount_received' => 4900, 'currency' => 'usd', 'customer' => 'cus_1', 'setup_future_usage' => 'off_session',
            'metadata' => ['invoice' => $this->invoice()->ulid], 'payment_method' => ['id' => 'pm_1', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 4, 'exp_year' => 2030]], ...$change,
        ];
    }

    private function hook(array $message, ?string $secret = null, ?int $time = null): TestResponse
    {
        $body = json_encode($message);
        $time ??= now()->timestamp;
        $this->context()->forget();

        try {
            return $this->call('POST', 'http://'.config('platform.central_domain').'/hooks/stripe', server: ['HTTP_STRIPE_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret ?? self::SECRET), 'CONTENT_TYPE' => 'application/json'], content: $body);
        } finally {
            $this->context()->enterPlatform();
        }
    }

    private function saveCard(): void
    {
        BillingProfile::of($this->tenant->id)->fill(['gateway' => 'stripe', 'customer_ref' => 'cus_1', 'card_ref' => 'pm_1', 'card_brand' => 'visa', 'card_last4' => '4242', 'card_expires' => '04/2030', 'auto_pay' => true])->save();
    }

    private function later(string $time): void
    {
        Carbon::setTestNow($time);
        $this->artisan('billing:run')->assertSuccessful();
        $this->artisan('subscriptions:advance')->assertSuccessful();
        $this->context()->enterPlatform();
    }

    private function state(): string
    {
        return Subscription::query()->where('tenant_id', $this->tenant->id)->firstOrFail()->status->value;
    }

    public function test_an_owner_pays_on_the_page_of_stripe_and_return_page_and_webhook_post_it_once(): void
    {
        $invoice = $this->invoice();
        Http::fake([
            '*/v1/customers' => Http::response(['id' => 'cus_1']),
            '*/v1/checkout/sessions' => Http::response(['id' => 'cs_1', 'url' => 'https://checkout.stripe.example/cs_1']),
            '*/v1/checkout/sessions/cs_1' => Http::response(['id' => 'cs_1', 'client_reference_id' => $invoice->ulid, 'payment_status' => 'paid', 'payment_intent' => 'pi_1']),
            '*/v1/payment_intents/pi_1*' => Http::response($this->intent()),
        ]);
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $this->call_('post', $this->url($this->tenant, "/app/subscription/invoices/{$invoice->ulid}/pay"), ['keep_card' => 1])->assertRedirect('https://checkout.stripe.example/cs_1');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/checkout/sessions') && $r['line_items'][0]['price_data']['unit_amount'] == 4900 && $r['payment_intent_data']['setup_future_usage'] === 'off_session' && $r->hasHeader('Authorization', 'Bearer sk_test_1') && $r->hasHeader('Stripe-Version'));

        $this->call_('get', $this->url($this->tenant, "/app/subscription/invoices/{$invoice->ulid}?paid=cs_1"));
        $this->context()->enterPlatform();
        $this->assertSame('paid', $this->invoice()->status);

        $this->hook(['id' => 'evt_1', 'type' => 'payment_intent.succeeded', 'data' => ['object' => ['id' => 'pi_1']]])->assertOk();
        $this->hook(['id' => 'evt_1', 'type' => 'payment_intent.succeeded', 'data' => ['object' => ['id' => 'pi_1']]])->assertOk();
        $this->assertSame(1, PlatformPayment::query()->count());
        $this->assertSame(1, DB::table('gateway_events')->count());
        $this->assertSame(['pm_1', '4242', '04/2030'], array_values(BillingProfile::of($this->tenant->id)->only(['card_ref', 'card_last4', 'card_expires'])));
    }

    public function test_the_session_of_another_invoice_pays_nothing(): void
    {
        Http::fake(['*/v1/checkout/sessions/cs_9' => Http::response(['id' => 'cs_9', 'client_reference_id' => (string) Str::ulid(), 'payment_status' => 'paid', 'payment_intent' => 'pi_9'])]);
        $this->assertFalse(app(Cards::class)->returned($this->invoice(), 'cs_9'));
        $this->assertSame('open', $this->invoice()->status);
    }

    public function test_a_message_without_the_right_signature_changes_nothing(): void
    {
        Http::fake();
        $message = ['id' => 'evt_1', 'type' => 'payment_intent.succeeded', 'data' => ['object' => $this->intent()]];
        $this->hook($message, 'whsec_wrong')->assertStatus(400);
        $this->hook($message, time: now()->subMinutes(10)->timestamp)->assertStatus(400);
        $this->hook($message, '')->assertStatus(400);
        $this->assertSame(0, DB::table('gateway_events')->count());
        $this->assertSame('open', $this->invoice()->status);
        Http::assertNothingSent();
    }

    public function test_a_message_that_could_not_be_handled_is_taken_again(): void
    {
        Http::fake(['*/v1/payment_intents/pi_1*' => Http::sequence()->push(['error' => ['message' => 'Down']], 503)->push($this->intent())]);
        $message = ['id' => 'evt_1', 'type' => 'payment_intent.succeeded', 'data' => ['object' => ['id' => 'pi_1']]];
        $this->hook($message)->assertServerError();
        $this->assertSame('open', $this->invoice()->status);
        $this->hook($message)->assertOk();
        $this->assertSame('paid', $this->invoice()->status);
    }

    public function test_a_saved_card_renews_the_subscription_by_itself(): void
    {
        app(Cards::class)->take($this->intent());
        $this->saveCard();
        Http::fake(['*/v1/payment_intents' => fn () => Http::response($this->intent(['id' => 'pi_2', 'payment_method' => 'pm_1', 'setup_future_usage' => null]))]);
        $this->later('2026-06-24 10:00:00');
        $this->assertSame('open', $this->invoice()->status);
        $this->later('2026-07-01 11:00:00');
        $this->assertSame(['paid', 'active'], [$this->invoice()->status, $this->state()]);
        $this->assertSame('2026-08-01', Subscription::query()->firstOrFail()->current_period_end->toDateString());
        $this->later('2026-07-01 12:00:00');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Idempotency-Key', 'attempt-a'.PaymentAttempt::query()->value('id')) && $r['off_session'] === 'true');
    }

    public function test_a_declined_card_is_tried_again_on_the_set_days_and_then_the_subscription_ends(): void
    {
        app(Cards::class)->take($this->intent());
        $this->saveCard();
        app(PlatformSettings::class)->update(['card_retry_days' => [1, 3]]);
        Http::fake(['*/v1/payment_intents' => Http::response(['error' => ['type' => 'card_error', 'message' => 'Your card has insufficient funds.']], 402)]);
        $this->later('2026-06-24 10:00:00');

        foreach (['2026-07-01 11:00' => 1, '2026-07-01 12:00' => 1, '2026-07-02 12:00' => 2, '2026-07-04 12:00' => 2, '2026-07-05 13:00' => 3, '2026-07-07 13:00' => 3] as $time => $tries) {
            $this->later("{$time}:00");
            $this->assertSame($tries, $this->invoice()->attempts, $time);
        }

        $this->assertSame('grace', $this->state());
        $this->assertSame('Your card has insufficient funds.', PaymentAttempt::query()->latest('id')->value('message'));
        $this->later('2026-07-09 13:00:00');
        $this->assertSame('expired', $this->state());

        // Paying the same invoice brings everything back.
        app(Cards::class)->take($this->intent(['id' => 'pi_7']));
        $this->assertSame('active', $this->state());
    }

    public function test_a_lost_answer_is_looked_up_and_never_charged_twice(): void
    {
        app(Cards::class)->take($this->intent());
        $this->saveCard();
        $this->later('2026-06-24 10:00:00');
        Http::fake(['*/v1/payment_intents' => Http::response('', 502)]);
        $this->later('2026-07-01 11:00:00');
        $attempt = PaymentAttempt::query()->firstOrFail();
        $this->assertSame(['unsure', 0], [$attempt->state, $this->invoice()->attempts]);

        Http::swap(new Factory);
        Http::fake(fn (Request $r) => $r->method() === 'GET' ? Http::response(['data' => [$this->intent(['id' => 'pi_2', 'payment_method' => 'pm_1', 'metadata' => ['attempt' => "a{$attempt->id}"]])]]) : Http::response('', 500));
        $this->later('2026-07-01 12:30:00');
        $this->assertSame(['paid', 'paid'], [$attempt->refresh()->state, $this->invoice()->status]);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }

    public function test_a_refund_through_stripe_counts_once_and_one_that_fails_later_gives_the_room_back(): void
    {
        app(Cards::class)->take($this->intent());
        $invoice = $this->invoice();
        $payment = $invoice->payments->first();
        Http::fake(['*/v1/refunds' => Http::response(['id' => 're_1', 'status' => 'pending'])]);
        $make = fn (string $id) => app(Refunds::class)->make($payment, [$invoice->lines->first()->id => '20'], 'Outage', $id);
        $id = (string) Str::uuid();
        $refund = $make($id);
        $this->assertSame($refund->id, $make($id)->id);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['amount'] == 2000 && $r['payment_intent'] === 'pi_1' && $r->hasHeader('Idempotency-Key', "refund-{$refund->ulid}"));
        $this->assertSame(['asking', '20.0000'], [$refund->state, $payment->refresh()->refunded]);

        $told = fn (string $status) => $this->hook(['id' => "evt_{$status}", 'type' => 'refund.updated', 'data' => ['object' => ['id' => 're_1', 'status' => $status, 'amount' => 2000, 'currency' => 'usd', 'payment_intent' => 'pi_1', 'metadata' => ['refund' => $refund->ulid]]]])->assertOk();
        $told('succeeded');
        $this->assertSame('done', $refund->refresh()->state);
        $told('failed');
        $this->assertSame(['failed', '0.0000'], [$refund->refresh()->state, $payment->refresh()->refunded]);

        // One that was made on the site of Stripe is written down too, also when it is told twice.
        foreach (['a', 'b'] as $n) {
            $this->hook(['id' => "evt_{$n}", 'type' => 'refund.created', 'data' => ['object' => ['id' => 're_2', 'status' => 'succeeded', 'amount' => 4900, 'currency' => 'usd', 'payment_intent' => 'pi_1', 'metadata' => []]]])->assertOk();
        }
        $this->assertSame([2, '49.0000'], [PlatformRefund::query()->count(), $payment->refresh()->refunded]);
    }

    public function test_connecting_checks_the_key_and_a_wrong_one_is_not_saved(): void
    {
        PaymentGateway::query()->delete();
        $this->signInAdmin($this->admin());
        Http::fake(['*/v1/account' => Http::sequence()->push(['error' => ['message' => 'Invalid API Key']], 401)->push(['id' => 'acct_1', 'settings' => ['dashboard' => ['display_name' => 'Swiftroute']]])]);
        $save = fn () => $this->call_('put', $this->adminUrl('/settings/stripe'), ['secret_key' => 'sk_test_abcdefgh', 'webhook_secret' => 'whsec_abcdefgh']);
        $save();
        $this->assertSame(0, PaymentGateway::query()->count());
        $save();
        $gateway = Stripe::account();
        $this->assertSame(['Swiftroute', true], [$gateway->account_name, $gateway->is_test]);
        $this->assertStringNotContainsString('sk_test_abcdefgh', (string) DB::table('payment_gateways')->value('credentials'));
        $this->call_('get', $this->adminUrl('/settings'))->assertOk()->assertSee('Swiftroute')->assertDontSee('sk_test_abcdefgh')->assertSee('not yet tried with a real account');
    }

    public function test_the_card_can_be_removed_and_other_currencies_are_paid_by_bank(): void
    {
        $this->saveCard();
        Http::fake(['*/detach' => Http::response(['id' => 'pm_1'])]);
        app(Cards::class)->forget(BillingProfile::of($this->tenant->id));
        $this->assertNull(BillingProfile::of($this->tenant->id)->card_ref);
        $this->assertTrue(Stripe::isOpen('PKR'));
        $this->assertFalse(Stripe::isOpen('KWD'));
        $this->assertSame([4999, 500], [Stripe::units(Money::of('49.99', 'USD')), Stripe::units(Money::of('500', 'JPY'))]);
    }
}
