<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Address;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShippingSettings;
use App\Modules\Website\Notifications\CustomerWelcome;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\Operations;
use Tests\TestCase;

/** Booking on the public website, and the account of a customer. */
class WebBookingTest extends TestCase
{
    use Operations, RefreshDatabase;

    private Tenant $tenant;

    private Branch $lahore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->lahore = $this->branch($this->tenant, 'LHE');
        $this->branch($this->tenant, 'KHI', 'Karachi');
        $this->rates($this->tenant);
    }

    private function input(array $change = []): array
    {
        return [...collect($this->bookingInput($this->tenant, $this->lahore, $change))->except('origin_branch')->all(), 'operation_id' => (string) Str::uuid()];
    }

    private function send(array $input, string $path = '/book')
    {
        return $this->call_('postJson', $this->url($this->tenant, $path), $input);
    }

    private function shipments(): int
    {
        return $this->in($this->tenant, fn () => Shipment::query()->count());
    }

    public function test_a_visitor_books_and_opens_the_confirmation(): void
    {
        $this->call_('get', $this->url($this->tenant, '/book'))->assertOk()->assertSee('id="booking"', false);
        $input = $this->input();
        $quote = $this->send($input, '/book/quote')->assertOk()->json();
        $this->assertSame('436.45', $quote['total']['amount'] ?? preg_replace('/[^\d.]/', '', $quote['total']));
        $this->call_('get', $this->url($this->tenant, '/rates?from_city=Lahore&to_city=Karachi&weight=2.2'))->assertSee('436.45'); // the calculator shows the same
        $url = $this->send($input)->assertCreated()->json('url');
        $this->assertSame($url, $this->send($input)->assertCreated()->json('url')); // the button pressed twice
        $this->assertSame(1, $this->shipments());

        $shipment = $this->in($this->tenant, fn () => Shipment::query()->sole());
        $this->assertSame(['website', $this->lahore->id, 'booked', null], [$shipment->source, $shipment->origin_branch_id, $shipment->status, $shipment->merchant_id]);
        $this->call_('get', $url)->assertOk()->assertSee($shipment->tracking_no)->assertSee('noindex', false);
        $this->call_('get', str_replace($shipment->ulid, strtolower((string) Str::ulid()), $url))->assertForbidden();
        preg_match('/href="([^"]*\/book\/label[^"]*)"/', $this->call_('get', $url)->getContent(), $label);
        $this->call_('get', html_entity_decode($label[1]))->assertOk()->assertSee($shipment->tracking_no);
        $this->call_('get', html_entity_decode($label[1]).'&paper=a4')->assertOk();
        $this->travel(31)->days();
        $this->call_('get', $url)->assertForbidden();
    }

    public function test_a_visitor_cannot_do_what_staff_can(): void
    {
        $merchant = $this->merchant($this->tenant, ['billing_type' => 'account']);
        $this->send($this->input(['cod_amount' => '5000', 'freight' => '1', 'discount' => '100', 'merchant' => $merchant->ulid, 'origin_branch' => 'x']))->assertCreated();
        $shipment = $this->in($this->tenant, fn () => Shipment::query()->sole());
        $this->assertNull($shipment->merchant_id);
        $this->assertSame('0.0000', (string) $shipment->cod_amount);
        $this->assertSame('436.4500', (string) $shipment->total_amount);
        $this->send($this->input(['payment_method' => 'account']))->assertUnprocessable();
        $this->send([...$this->input(), 'website' => 'spam'])->assertUnprocessable();
        $this->send($this->input(['pieces' => [['weight' => '-1']]]))->assertJsonValidationErrors('pieces.0.weight');
        $this->assertSame(1, $this->shipments());
    }

    public function test_the_sender_city_decides_the_branch(): void
    {
        $quetta = $this->input(['sender' => ['city' => 'Quetta']]);
        $this->send($quetta)->assertUnprocessable()->assertJsonFragment(['message' => 'We do not collect in Quetta yet. Please contact us.']);
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $charges = $this->in($this->tenant, fn () => ShippingSettings::current())->only(['weight_step', 'fuel_percent', 'insurance_percent', 'cod_fee_percent', 'cod_fee_minimum', 'tax_name', 'tax_percent']);
        $this->call_('put', $this->url($this->tenant, '/app/operations/charges'), [...$charges, 'online_branch' => $this->lahore->ulid])->assertSessionHasNoErrors();
        $this->flushSession();
        $this->send($quetta)->assertCreated();
        $this->send($this->input(['sender' => ['city' => 'KARACHI']]))->assertCreated();
        $this->assertSame(['LHE', 'KHI'], $this->in($this->tenant, fn () => Shipment::query()->with('origin')->oldest('id')->get()->pluck('origin.code')->all()));
    }

    public function test_no_price_and_no_branch_close_online_booking_politely(): void
    {
        $this->send($this->input(['receiver' => ['country' => 'DE', 'city' => 'Berlin']]))->assertUnprocessable()->assertJsonFragment(['message' => 'Standard is not available for international shipments.']);
        $empty = $this->tenant('beta');
        $this->call_('get', $this->url($empty, '/book'))->assertOk()->assertSee('Online booking is closed at the moment');
        $this->context()->runAsPlatform(fn () => $this->tenant->subscription()->update(['status' => 'expired']));
        $this->send($this->input())->assertUnprocessable();
        $this->assertSame(0, $this->shipments());
    }

    public function test_a_customer_signs_up_and_sees_only_their_shipments(): void
    {
        $join = fn (string $email) => $this->call_('post', $this->url($this->tenant, '/customer-login'), ['name' => 'Omid Sattar', 'email' => $email]);
        $answer = $join('Omid@Example.com')->assertRedirect()->headers->get('Location');
        $user = $this->in($this->tenant, fn () => User::query()->where('email', 'omid@example.com')->sole());
        $token = null;
        Notification::assertSentTo($user, CustomerWelcome::class, function ($mail) use ($user, &$token) {
            $token = $this->in($this->tenant, fn () => $mail->toMail($user))->actionUrl;

            return true;
        });
        $this->call_('post', $token, ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])->assertRedirect();
        $this->flushSession();
        $this->assertSame($answer, $join('omid@example.com')->assertRedirect()->headers->get('Location')); // no hint that the account exists
        $this->assertSame(1, $this->in($this->tenant, fn () => User::query()->where('type', 'customer')->count()));

        $this->signIn($this->tenant, $user);
        $this->send([...$this->input(), 'remember' => true])->assertCreated();
        $mine = $this->in($this->tenant, fn () => Shipment::query()->sole());
        $this->assertSame(1, $this->in($this->tenant, fn () => Address::query()->where('user_id', $user->id)->count()));
        $foreign = $this->book($this->tenant, $this->lahore);
        $this->call_('get', $this->url($this->tenant, '/account'))->assertOk()->assertSee($mine->tracking_no)->assertDontSee($foreign->tracking_no);
        $this->call_('get', $this->url($this->tenant, "/account/shipments/{$mine->ulid}"))->assertOk();
        $this->call_('get', $this->url($this->tenant, "/account/shipments/{$foreign->ulid}"))->assertNotFound();
        $this->call_('get', $this->url($this->tenant, "/account/shipments/print/labels?s[]={$foreign->ulid}"))->assertNotFound();

        // Another customer's address and account stay out of reach.
        $address = $this->in($this->tenant, fn () => Address::query()->sole());
        $this->signIn($this->tenant, $this->customer($this->tenant, 'Rosa Lindgren'));
        $this->call_('get', $this->url($this->tenant, "/account/recipients/{$address->ulid}"))->assertNotFound();
        $this->call_('delete', $this->url($this->tenant, "/account/recipients/{$address->ulid}"))->assertNotFound();
        $this->call_('get', $this->url($this->tenant, "/account/shipments/{$mine->ulid}"))->assertNotFound();
    }

    public function test_one_default_address(): void
    {
        $this->signIn($this->tenant, $customer = $this->customer($this->tenant));
        $address = ['name' => 'Omid', 'phone' => '+92 300 1234567', 'line1' => '1 Road', 'city' => 'Lahore', 'country' => 'PK', 'kind' => 'pickup', 'is_default' => '1'];
        $places = $this->url($this->tenant, '/account/places');
        $this->call_('post', $places, [...$address, 'label' => 'Home'])->assertSessionHasNoErrors();
        $this->call_('post', $places, [...$address, 'label' => 'Work'])->assertSessionHasNoErrors();
        $this->call_('post', $places, [...$address, 'kind' => 'warehouse'])->assertSessionHasErrors('kind'); // for merchants
        $this->assertSame(['Work'], $this->in($this->tenant, fn () => Address::query()->ownedBy($customer)->where('is_default', true)->pluck('label')->all()));
    }
}
