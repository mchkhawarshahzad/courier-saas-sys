<?php

namespace Tests\Feature;

use App\Modules\Api\ApiKeys;
use App\Modules\Api\Models\ApiKey;
use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\CarrierAdapter;
use App\Modules\Carriers\CarrierError;
use App\Modules\Carriers\CarrierProgress;
use App\Modules\Carriers\Handovers;
use App\Modules\Carriers\Models\CarrierAccount;
use App\Modules\Carriers\Models\CarrierInvoice;
use App\Modules\Carriers\Models\CarrierPickup;
use App\Modules\Carriers\Models\CarrierShipment;
use App\Modules\Carriers\TrackCarrier;
use App\Modules\Finance\Books;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Partners;
use App\Modules\Partners\PartnerStatements;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as Incoming;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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
            $outer = app('request');
            app('auth')->forgetGuards();
            app()->forgetScopedInstances();
            $answer = app(Kernel::class)->handle($inner);
            $body = $answer->getContent();
            $was ? $this->context()->enter($was) : null;
            app()->instance('request', $outer);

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

    /** @return array{Shipment, CarrierAccount, Branch} a parcel with cash at our branch, and an account linked to a partner */
    private function handover(array $change = [], bool $linked = true): array
    {
        $branch = $this->branch($this->we, 'ISB', 'Islamabad');
        $this->rates($this->we);
        $merchant = $this->merchant($this->we);
        $account = $this->account();
        $this->in($this->we, function () use ($account, $linked) {
            $partner = $linked ? Partner::create(['kind' => 'delivery', 'code' => 'BETA', 'name' => 'Beta']) : null;
            $partner && app(Partners::class)->agree($this->owner($this->we), $partner, ['number' => 'B-1', 'starts_on' => '2020-01-01', 'ends_on' => null, 'note' => null], [['event' => 'delivery', 'service_type_id' => null, 'type' => 'fixed', 'value' => '40']], null);
            $account->update(['is_active' => true, 'checked_at' => now(), 'partner_id' => $partner?->id]);
        });
        $shipment = $this->ready($this->we, $branch, ['merchant' => $merchant->ulid, 'receiver' => ['city' => 'Karachi'], 'cod_amount' => '900', ...$change]);

        return [$shipment, $account, $branch];
    }

    private function there(): Shipment
    {
        return $this->in($this->partner, fn () => Shipment::query()->with('origin', 'destination')->latest('id')->firstOrFail());
    }

    private function sync(Shipment $s): CarrierShipment
    {
        return $this->in($this->we, fn () => app(CarrierProgress::class)->sync(CarrierShipment::query()->where('shipment_id', $s->id)->latest('id')->firstOrFail()));
    }

    public function test_a_parcel_goes_to_a_partner_and_its_cash_commission_and_charges_end_in_one_statement(): void
    {
        $this->partnerAnswers();
        $this->branch($this->partner, 'PIN', 'Islamabad');
        [$s, $account, $branch] = $this->handover();
        $url = $this->url($this->we, "/app/shipments/{$s->ulid}/carrier");
        $this->signIn($this->we, $owner = $this->owner($this->we));
        $this->get($this->url($this->we, "/app/shipments/{$s->ulid}"))->assertOk()->assertSee('Hand to a carrier');
        $this->get($url)->assertOk()->assertSee('Asking for prices');
        $rates = $this->get("{$url}/rates/{$account->ulid}")->assertOk()->assertSee('Standard')->getContent();
        preg_match('/name="offer" value="([^"]+)"/', $rates, $m);
        $this->signIn($this->we, $owner)->post($url, ['offer' => $m[1]])->assertSessionHas('error', fn ($e) => str_contains($e, 'telephone number'));
        $this->in($this->we, fn () => $branch->update(['phone' => '+92 51 5550100']));
        $this->signIn($this->we, $owner)->post($url, ['offer' => $m[1]])->assertSessionHas('status', fn ($t) => str_contains($t, 'Booked with Beta under'));
        $this->signIn($this->we, $owner)->post($url, ['offer' => $m[1]])->assertSessionHas('error', 'It is with a carrier already.');
        $theirs = $this->there();
        $this->assertSame([$s->tracking_no, '900.0000', 1], [$theirs->order_ref, $theirs->cod_amount, $this->in($this->partner, fn () => Shipment::query()->count())]);
        $h = $this->in($this->we, fn () => CarrierShipment::query()->sole());
        $this->assertSame([$theirs->tracking_no, $theirs->total_amount, true], [$h->number, $h->price, $h->label_file_id !== null]);
        $this->signIn($this->we, $owner)->get("{$url}/{$h->ulid}/label")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Nobody else moves it now.
        $this->refused('is with Beta', $this->we, fn () => $this->move($this->we, $s, 'sorting'));

        // Their steps become ours. Steps they did not report are kept, but not shown to customers.
        $khi = $this->in($this->partner, fn () => Branch::query()->where('code', 'KHI')->sole());
        [$from, $to] = [$theirs->origin, $theirs->destination ?? $khi];
        $this->move($this->partner, $theirs, 'received_origin', $from);
        $this->sync($s);
        $this->assertSame('in_transit', $s->refresh()->status);
        $this->assertSame('carrier', $this->in($this->we, fn () => $s->pieces()->value('holder_type')));
        $this->travel(1)->minutes();
        foreach ([['sorting', $from], ['dispatched_origin', null], ['received_destination', $to], ['out_for_delivery', null]] as [$step, $at]) {
            $this->move($this->partner, $theirs, $step, $at);
        }
        $this->sync($s);
        $this->sync($s);
        $this->assertSame('out_for_delivery', $s->refresh()->status);
        $this->assertSame([], $this->in($this->we, fn () => $s->events()->where('is_public', true)->where('to_status', 'received_destination')->pluck('id')->all()));
        $this->get($this->url($this->we, "/track?n={$s->tracking_no}"))->assertOk()->assertSee('On the way with our partner')->assertSee('Out for delivery');

        $this->travel(1)->minutes();
        $this->move($this->partner, $theirs, 'delivered');
        $done = $this->sync($s);
        $this->assertSame(['done', null, 'delivered'], [$done->state, $done->problem, $s->refresh()->status]);
        $this->assertHolds(['partner_cash' => '900.00', 'cod_payable' => '900.00', 'partner_payable' => '40.00'], $this->we, 'delivered');

        // Their invoice: one parcel as agreed.
        $this->signIn($this->we, $owner);
        $list = fn (string $csv) => UploadedFile::fake()->createWithContent('list.csv', $csv);
        $this->post($this->url($this->we, '/app/carriers/invoices'), ['account' => $account->ulid, 'number' => 'B-77', 'currency' => 'PKR', 'invoiced_on' => '2026-01-01', 'file' => $list("Tracking no,Amount\n{$h->number},{$h->price}\n")])->assertSessionHasNoErrors()->assertRedirect();
        $invoice = $this->in($this->we, fn () => CarrierInvoice::query()->sole());
        $this->get($page = $this->url($this->we, "/app/carriers/invoices/{$invoice->ulid}"))->assertOk()->assertSee('As agreed')->assertSee('Accept for payment');
        $this->post("{$page}/accept", ['operation_id' => (string) Str::uuid()])->assertSessionHas('status');
        $charge = number_format((float) $h->price, 2, '.', '');
        $this->assertHolds(['carrier_costs' => $charge, 'partner_payable' => bcadd($charge, '40', 2)], $this->we, 'invoice');

        // One statement: 900 collected, less commission and charges.
        $partner = $this->in($this->we, fn () => Partner::query()->sole());
        $this->get($this->url($this->we, "/app/partners/{$partner->ulid}"))->assertOk()->assertSee('Our cash they collected');
        $statement = $this->in($this->we, fn () => app(PartnerStatements::class)->prepare($owner, $partner, 'PKR', now('Asia/Karachi')->toDateString(), ['amount' => null, 'note' => null], (string) Str::uuid()));
        $rest = bcsub('900', bcadd($charge, '40', 4), 4);
        $this->assertSame(bcmul($rest, '-1', 4), $statement->net);
        $show = $this->url($this->we, "/app/partners/{$partner->ulid}/statements/{$statement->ulid}");
        $this->get($show)->assertOk()->assertSee('They pay us')->assertSee('B-77');
        $this->in($this->we, fn () => app(PartnerStatements::class)->approve($this->staff($this->we, 'finance_manager'), $statement));
        $this->assertHolds(['partner_cash' => '0.00', 'partner_payable' => number_format(-(float) $rest, 2, '.', '')], $this->we, 'approved');
        $this->in($this->we, fn () => app(PartnerStatements::class)->discard($statement));
        $this->assertHolds(['partner_cash' => '900.00', 'partner_payable' => bcadd($charge, '40', 2)], $this->we, 'discarded');
        $statement = $this->in($this->we, function () use ($owner, $partner) {
            $s = app(PartnerStatements::class)->prepare($owner, $partner, 'PKR', now('Asia/Karachi')->toDateString(), ['amount' => null, 'note' => null], (string) Str::uuid());
            app(PartnerStatements::class)->approve($this->staff($this->we, 'finance_manager'), $s);

            return $s;
        });
        $bank = $this->bank($this->we);
        $this->post($this->url($this->we, "/app/partners/{$partner->ulid}/statements/{$statement->ulid}/pay"), ['from' => "bank:{$bank->ulid}", 'reference' => 'TT-9'])->assertSessionHas('status');
        $this->assertHolds(['bank' => number_format((float) $rest, 2, '.', ''), 'partner_cash' => '0.00', 'partner_payable' => '0.00', 'cod_payable' => '900.00'], $this->we, 'paid');
        $this->assertSame('reconciled', $this->in($this->we, fn () => CashCollection::query()->where('kind', 'delivery')->sole())->state);
        $this->get($this->url($this->we, "/app/partners/{$partner->ulid}/statements/{$statement->ulid}/pdf"))->assertOk();
        $this->in($this->we, fn () => JournalEntry::query()->orderBy('id')->get())->each(fn ($e) => $this->get($this->url($this->we, "/app/accounts/journal/{$e->ulid}"))->assertOk());
    }

    public function test_a_lost_answer_never_books_twice(): void
    {
        [$s, $account, $branch] = $this->handover();
        $this->in($this->we, fn () => $branch->update(['phone' => '+92 51 5550100']));
        $owner = $this->owner($this->we);
        $calls = [];
        $answers = [Http::response('', 502), Http::response(['data' => ['number' => 'B1', 'status' => 'booked', 'total' => ['amount' => '350.0000', 'currency' => 'PKR']]])];
        Http::fake(function (Request $r) use (&$calls, &$answers) {
            if ($r->method() === 'POST') {
                $calls[] = $r->header('Idempotency-Key')[0];

                return array_shift($answers);
            }

            return Http::response('', 503);
        });
        $book = fn () => $this->in($this->we, fn () => app(Handovers::class)->book($owner, $s, $account, ['service' => 'STD', 'price' => '350', 'currency' => 'PKR']));
        $h = $book();
        $this->assertSame('unsure', $h->state);
        $this->refused('with a carrier already', $this->we, $book);
        $this->refused('is with Beta', $this->we, fn () => $this->move($this->we, $s, 'sorting'));
        $h = $this->in($this->we, fn () => app(Handovers::class)->again($h));
        $this->assertSame(['booked', 'B1', null], [$h->state, $h->number, $h->label_file_id]);
        $this->assertSame([$h->ulid, $h->ulid], $calls, 'The same key both times.');
        $this->refused('cannot be asked again', $this->we, fn () => app(Handovers::class)->again($h));

        // A request that died while booking is not left hanging.
        $second = $this->ready($this->we, $branch);
        $this->in($this->we, fn () => CarrierShipment::create(['shipment_id' => $second->id, 'account_id' => $account->id, 'branch_id' => $branch->id, 'user_id' => $owner->id, 'state' => 'booking']));
        $this->travel(6)->minutes();
        Queue::fake();
        $this->artisan('carriers:track')->assertSuccessful();
        Queue::assertPushed(TrackCarrier::class, 1);
        $lost = $this->in($this->we, fn () => CarrierShipment::query()->where('shipment_id', $second->id)->sole());
        $this->assertSame('unsure', $lost->state);
        $page = $this->url($this->we, "/app/shipments/{$second->ulid}");
        $this->signIn($this->we, $owner)->get($page)->assertOk()->assertSee('It may be booked there')->assertSee('Ask again');
        $this->post("{$page}/carrier/{$lost->ulid}/found", ['booked' => 1])->assertSessionHasErrors('number');
        $this->post("{$page}/carrier/{$lost->ulid}/found", ['booked' => 0])->assertSessionHas('status');
        $this->move($this->we, $second, 'sorting');

        // A clear no is a no, and the parcel is free at once.
        $answers = [Http::response(['message' => 'We do not go there.'], 422)];
        $third = $this->ready($this->we, $branch);
        $h = $this->in($this->we, fn () => app(Handovers::class)->book($owner, $third, $account, ['service' => 'STD']));
        $this->assertSame('failed', $h->state);
        $this->assertStringContainsString('We do not go there.', $h->problem);
        $this->move($this->we, $third, 'sorting');
    }

    public function test_prices_show_who_did_not_answer_and_cannot_be_changed_on_the_way(): void
    {
        [$s, $account, $branch] = $this->handover([], false);
        Http::fake(fn () => Http::response('', 500));
        $url = $this->url($this->we, "/app/shipments/{$s->ulid}/carrier");
        $this->signIn($this->we, $this->owner($this->we))->get("{$url}/rates/{$account->ulid}")->assertOk()->assertSee('No answer')->assertDontSee('name="offer"', false);
        $this->post($url, ['offer' => 'made up'])->assertSessionHas('error', 'This price is no longer valid. Load the page again.');
        // The receiver pays, and nobody would settle that with us.
        $this->refused('Link this account to a partner', $this->we, fn () => app(Handovers::class)->book($this->owner($this->we), $s, $account, ['service' => 'STD']));
        $this->signIn($this->we, $this->staff($this->we, 'accountant'))->get($url)->assertForbidden();
        $this->signIn($this->partner, $this->owner($this->partner))->get($this->url($this->partner, "/app/shipments/{$s->ulid}/carrier"))->assertNotFound();
    }

    public function test_a_local_company_is_kept_by_hand_and_marked_as_such(): void
    {
        [$s, , $branch] = $this->handover(['cod_amount' => null], false);
        $this->signIn($this->we, $owner = $this->owner($this->we))->post($this->url($this->we, '/app/carriers'), ['carrier' => 'manual', 'name' => 'Swat Riders'])->assertSessionHas('status', 'Saved.');
        $local = $this->in($this->we, fn () => CarrierAccount::query()->where('carrier', 'manual')->sole());
        $url = $this->url($this->we, "/app/shipments/{$s->ulid}/carrier");
        $this->post($url, ['account' => $local->ulid, 'currency' => 'PKR'])->assertSessionHasErrors('number');
        $this->post($url, ['account' => $local->ulid, 'number' => 'SW-1', 'price' => '150', 'currency' => 'PKR'])->assertSessionHas('status');
        $h = $this->in($this->we, fn () => CarrierShipment::query()->sole());
        $this->get($page = $this->url($this->we, "/app/shipments/{$s->ulid}"))->assertOk()->assertSee('typed in by hand')->assertSee('SW-1');
        $at = fn (int $minutes) => now('Asia/Karachi')->addMinutes($minutes)->format('Y-m-d\TH:i');
        $this->post("{$url}/{$h->ulid}/leave")->assertSessionHas('status');
        $this->assertSame('in_transit', $s->refresh()->status);
        $this->travel(2)->hours();
        $this->post("{$url}/{$h->ulid}/typed", ['group' => 'delivered', 'at' => $at(0)])->assertSessionHasErrors('recipient');
        $this->post("{$url}/{$h->ulid}/typed", ['group' => 'delivered', 'at' => $at(90), 'recipient' => 'Gul'])->assertSessionHas('error', 'That time has not come yet.');
        $this->post("{$url}/{$h->ulid}/typed", ['group' => 'failed', 'at' => $at(-60), 'words' => 'Nobody home'])->assertSessionHas('status');
        $this->assertSame('delivery_failed', $s->refresh()->status);
        $this->post("{$url}/{$h->ulid}/typed", ['group' => 'delivered', 'at' => $at(-30), 'recipient' => 'Gul', 'place' => 'Mingora'])->assertSessionHas('status');
        $this->assertSame('delivered', $s->refresh()->status);
        $this->assertTrue($s->delivered_at->lt(now()->subMinutes(20)), 'Delivered when they said, not when we typed it.');
        $this->get($page)->assertOk()->assertSee('typed in by')->assertSee('Gul');
        $this->assertBooksRight($this->we);

        // Returned to us: it is at our branch again, on its way home.
        $back = $this->ready($this->we, $branch);
        $h = $this->in($this->we, fn () => app(Handovers::class)->book($owner, $back, $local, ['number' => 'SW-2']));
        $this->in($this->we, fn () => app(Handovers::class)->typed($owner, $h, 'returned', 'Refused by the receiver', now()->toIso8601String(), null, null));
        $this->assertSame(['returning', $branch->id, 'branch'], $this->in($this->we, fn () => [$back->refresh()->status, $back->current_branch_id, $back->pieces()->value('holder_type')]));

        // Cancelled before it left: free again.
        $free = $this->ready($this->we, $branch);
        $h = $this->in($this->we, fn () => app(Handovers::class)->book($owner, $free, $local, ['number' => 'SW-3']));
        $this->refused('has this number already', $this->we, fn () => app(Handovers::class)->book($owner, $this->ready($this->we, $branch), $local, ['number' => 'SW-3']));
        $this->in($this->we, fn () => app(Handovers::class)->cancel($owner, $h, 'We go ourselves'));
        $this->move($this->we, $free, 'sorting');
    }

    public function test_only_what_was_accepted_of_an_invoice_is_owed(): void
    {
        [, , $branch] = $this->handover(['cod_amount' => null], false);
        $owner = $this->owner($this->we);
        $local = $this->in($this->we, fn () => CarrierAccount::create(['carrier' => 'manual', 'name' => 'Swat Riders', 'credentials' => [], 'is_active' => true]));
        foreach (['A' => '100', 'B' => '100', 'C' => '100', 'D' => null] as $number => $price) {
            $s = $this->ready($this->we, $branch);
            $this->in($this->we, fn () => app(Handovers::class)->book($owner, $s, $local, ['number' => $number, 'price' => $price, 'currency' => 'PKR']));
        }

        $this->signIn($this->we, $this->staff($this->we, 'accountant'));
        $index = $this->url($this->we, '/app/carriers/invoices');
        $send = fn (string $number, string $csv) => $this->post($index, ['account' => $local->ulid, 'number' => $number, 'currency' => 'PKR', 'invoiced_on' => '2026-01-01', 'tax' => '10', 'file' => UploadedFile::fake()->createWithContent('list.csv', $csv)]);
        $send('S-1', "Number;Price\nA;1\n")->assertSessionHas('error', fn ($e) => str_contains($e, '"Number" and "Amount"'));
        $send('S-1', "Number,Amount\nA,1x\n")->assertSessionHas('error', fn ($e) => str_contains($e, 'Row 2'));
        // A comes in two lines, freight and a surcharge.
        $send('S-1', "Number,Amount\nA,80\nA,20.00\nB,130\nC,90\nD,75\nX,500\n")->assertSessionHas('_token')->assertRedirect();
        $send('S-1', "Number,Amount\nA,80\n")->assertSessionHas('error', fn ($e) => str_contains($e, 'added already'));
        $invoice = $this->in($this->we, fn () => CarrierInvoice::query()->with('lines')->sole());
        $lines = $invoice->lines->keyBy('number');
        $this->assertSame(['A' => 'agreed', 'B' => 'dearer', 'C' => 'cheaper', 'D' => 'no_price', 'X' => 'unknown'], $lines->map->result->all());
        $page = "{$index}/{$invoice->ulid}";
        $this->get($page)->assertOk()->assertDontSee('Accept for payment');
        $this->post("{$page}/accept", ['operation_id' => (string) Str::uuid()])->assertSessionHas('error', 'Decide on every line first.');
        $this->put($page, ['lines' => [$lines['B']->ulid => 'refused', $lines['D']->ulid => 'accepted', $lines['X']->ulid => 'refused']])->assertSessionHas('status');
        $this->post("{$page}/accept", ['operation_id' => (string) Str::uuid()])->assertSessionHas('status');
        // 100 + 90 + 75, and the tax of 10.
        $this->assertHolds(['carrier_costs' => '265.00', 'suppliers' => '275.00'], $this->we, 'posted');
        $expense = $this->in($this->we, fn () => Expense::query()->sole());
        $this->refused('invoice of a carrier', $this->we, fn () => app(Books::class)->undoExpense($owner, $expense, 'Wrong'));

        // The same parcel again.
        $send('S-2', "Number,Amount\nA,100\nB,100\n");
        $second = $this->in($this->we, fn () => CarrierInvoice::query()->with('lines')->where('number', 'S-2')->sole());
        $this->assertSame(['repeated', 'agreed'], $second->lines->pluck('result')->all());
        $this->put("{$index}/{$second->ulid}", ['lines' => [$second->lines[0]->ulid => 'accepted']])->assertSessionHas('error', fn ($e) => str_contains($e, 'cannot be paid again'));

        $this->post("{$page}/discard", ['reason' => 'Sent by mistake'])->assertSessionHas('status');
        $this->assertHolds(['carrier_costs' => '0.00', 'suppliers' => '0.00'], $this->we, 'discarded');
        $this->put("{$index}/{$second->ulid}", ['lines' => [$second->lines[0]->ulid => 'accepted']])->assertSessionHas('status');
    }

    public function test_pickups_are_ordered_once_and_never_reported_without_an_answer(): void
    {
        [$s, $account, $branch] = $this->handover();
        $this->signIn($this->we, $this->owner($this->we));
        $url = $this->url($this->we, '/app/carriers/pickups');
        $this->get($url)->assertOk()->assertSee('No pickups ordered');
        $n = 0;
        Http::fake(function () use (&$n) {
            return ++$n === 1 ? Http::response('', 500) : Http::response(['data' => ['status' => 'open']]);
        });
        $order = ['account' => $account->ulid, 'branch' => $branch->ulid, 'day' => now('Asia/Karachi')->toDateString(), 'parcels' => 3, 'operation_id' => (string) Str::uuid()];
        $this->post($url, $order)->assertSessionHas('error');
        $this->get($url)->assertOk()->assertSee('No answer');
        $this->post($url, $order)->assertSessionHas('status');
        $this->post($url, $order)->assertSessionHas('status');
        $this->assertSame([2, 'asked'], [$n, $this->in($this->we, fn () => CarrierPickup::query()->sole())->state]);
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
