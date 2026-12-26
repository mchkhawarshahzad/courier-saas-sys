<?php

namespace Tests\Feature;

use App\Modules\Billing\Models\TenantFeatureOverride;
use App\Modules\Branches\Models\Branch;
use App\Modules\Merchants\Enums\MerchantStatus;
use App\Modules\Merchants\MerchantManager;
use App\Modules\Shipments\Models\Import;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentFilters;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Operations;
use Tests\TestCase;

class BookingTest extends TestCase
{
    use Operations, RefreshDatabase;

    private Tenant $tenant;

    private Branch $lahore;

    private Branch $karachi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->lahore = $this->branch($this->tenant, 'LHE');
        $this->karachi = $this->branch($this->tenant, 'KHI', 'Karachi');
        $this->rates($this->tenant);
        $this->signIn($this->tenant, $this->owner($this->tenant));
    }

    private function send(array $change = [], ?string $operation = null, bool $counter = false)
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();

        return $this->postJson($this->url($this->tenant, '/app/shipments'), [...$this->bookingInput($this->tenant, $this->lahore, $change), 'counter' => $counter, 'operation_id' => $operation ?? (string) Str::uuid()]);
    }

    private function last(): Shipment
    {
        return $this->in($this->tenant, fn () => Shipment::query()->with(['charges', 'events', 'pieces'])->latest('id')->firstOrFail());
    }

    public function test_a_booking_is_priced_to_the_cent(): void
    {
        // 2.2 kg against 40×30×25/5000 = 6 kg volume. Freight 350 + 1 kg × 40 = 390.
        $this->send(['pieces' => [['weight' => '2.2', 'length' => '40', 'width' => '30', 'height' => '25']], 'cod_amount' => '4999.99', 'declared_value' => '5000', 'insured' => true, 'discount' => '10'])->assertCreated();
        $s = $this->last();
        $this->assertSame(['2.200', '6.000', '6.000'], [$s->actual_weight, $s->volumetric_weight, $s->chargeable_weight]);
        $this->assertSame(['freight' => '390.0000', 'fuel' => '29.2500', 'cod' => '75.0000', 'insurance' => '50.0000', 'discount' => '-10.0000', 'tax' => '85.4800'], $s->charges->pluck('amount', 'kind')->all());
        $this->assertSame('619.7300', $s->total_amount);
        $this->assertSame($s->total_amount, bcadd('0', (string) array_reduce($s->charges->pluck('amount')->all(), fn ($t, $a) => bcadd($t, $a, 4), '0'), 4));
        $this->assertSame($this->karachi->id, $s->destination_branch_id); // from its coverage
        $this->assertSame('booked', $s->status);
    }

    public function test_the_quote_equals_what_is_booked(): void
    {
        $change = ['pieces' => [['weight' => '7.31']], 'cod_amount' => '900'];
        $quote = $this->postJson($this->url($this->tenant, '/app/shipments/quote'), $this->bookingInput($this->tenant, $this->lahore, $change))->assertOk();
        $this->send($change)->assertCreated();
        $this->assertSame($quote->json('total'), $this->last()->money('total_amount')->format());
        $this->assertSame($this->karachi->ulid, $quote->json('branch'));
    }

    public function test_new_rates_do_not_change_old_shipments(): void
    {
        $this->send()->assertCreated();
        $before = $this->last();
        $this->prices($this->tenant, [['weight_to' => null, 'amount' => '999']]);
        $this->assertSame($before->total_amount, $this->last()->total_amount);
        $this->send()->assertCreated();
        $this->assertSame('999.0000', $this->last()->charges->firstWhere('kind', 'freight')->amount);
    }

    public function test_the_same_request_twice_books_once(): void
    {
        $id = (string) Str::uuid();
        $first = $this->send(operation: $id)->assertCreated()->json('url');
        $this->assertSame($first, $this->send(operation: $id)->assertCreated()->json('url'));
        $this->assertSame(1, $this->in($this->tenant, fn () => Shipment::query()->count()));
    }

    public function test_office_counter_and_file_book_the_same(): void
    {
        Storage::fake('local');
        config(['queue.default' => 'sync']);
        $this->send(['cod_amount' => '1200', 'pieces' => [['weight' => '3.4']]])->assertCreated();
        $office = $this->last();
        $this->send(['cod_amount' => '1200', 'pieces' => [['weight' => '3.4']]], counter: true)->assertCreated();
        $counter = $this->last();
        $csv = "sender_name,sender_phone,sender_address,sender_city,receiver_name,receiver_phone,receiver_address,receiver_city,service,weight_kg,contents,cod_amount\nSana Sender,+92 300 5550101,12 Mall Road,Lahore,Rafiq Receiver,+92 300 5550101,12 Mall Road,Karachi,std,3.4,Books,1200\n";
        $this->call_('post', $this->url($this->tenant, '/app/imports'), ['file' => UploadedFile::fake()->createWithContent('orders.csv', $csv), 'origin_branch' => $this->lahore->ulid])->assertRedirect();
        $import = $this->in($this->tenant, fn () => Import::query()->firstOrFail());
        $this->assertSame('ready', $import->status);
        $this->call_('post', $this->url($this->tenant, "/app/imports/{$import->ulid}/confirm"))->assertRedirect();
        $file = $this->last();

        $own = ['id', 'ulid', 'tracking_no', 'awb_no', 'source', 'status', 'category', 'status_changed_at', 'created_at', 'updated_at', 'expected_delivery_at', 'current_branch_id'];
        $plain = fn (Shipment $s) => [collect($s->getAttributes())->except($own)->all(), $s->charges->map->only(['kind', 'description', 'amount'])->all(), $s->pieces->map->only(['weight', 'length', 'contents'])->all()];
        $this->assertEquals($plain($office), $plain($counter));
        $this->assertEquals($plain($office), $plain($file));
        $this->assertSame(['panel', 'counter', 'import'], [$office->source, $counter->source, $file->source]);
        // Handed over at the counter means received there, even for someone who may not handle parcels.
        $this->assertSame(['received_origin', $this->lahore->id], [$counter->status, $counter->current_branch_id]);
    }

    public function test_a_booking_officer_works_the_counter_of_their_branch_only(): void
    {
        $officer = $this->staff($this->tenant, 'booking_officer');
        $this->assign($this->tenant, $officer, [$this->lahore->ulid => 'branch']);
        $this->signIn($this->tenant, $officer);
        $this->send(counter: true)->assertCreated();
        $this->assertSame('received_origin', $this->last()->status);
        $this->send(['origin_branch' => $this->karachi->ulid])->assertUnprocessable();
        // Prices need their own permission.
        $this->send(['discount' => '5'])->assertUnprocessable()->assertJsonPath('message', 'You need the permission "Set prices" to give a discount or type a freight price.');
        $this->send(['freight' => '0'])->assertUnprocessable();
        $this->send(['discount' => '0.00'])->assertCreated();
    }

    public function test_input_is_checked(): void
    {
        $this->send(['pieces' => [['weight' => '0']]])->assertJsonValidationErrors('pieces.0.weight');
        $this->send(['pieces' => [['weight' => '1', 'length' => '10']]])->assertJsonValidationErrors(['pieces.0.width', 'pieces.0.height']);
        $this->send(['cod_amount' => '-5'])->assertJsonValidationErrors('cod_amount');
        $this->send(['cod_amount' => '1e9'])->assertJsonValidationErrors('cod_amount');
        $this->send(['receiver' => ['phone' => 'call me']])->assertJsonValidationErrors('receiver.phone');
        $this->send(['receiver' => ['country' => 'XX']])->assertJsonValidationErrors('receiver.country');
        $this->send(['payment_method' => 'account'])->assertJsonValidationErrors('merchant');
        $this->send(['discount' => '99999'])->assertUnprocessable()->assertJsonPath('message', 'The discount is higher than the charges.');
        $this->send(['pickup_date' => now()->subDays(3)->toDateString()])->assertUnprocessable();
        $this->send(['receiver' => ['country' => 'AE']])->assertUnprocessable(); // no international rate
        $this->assertSame(0, $this->in($this->tenant, fn () => Shipment::query()->count()));
    }

    public function test_merchants_must_be_active_and_have_an_account_to_charge(): void
    {
        $merchant = $this->merchant($this->tenant);
        $this->send(['merchant' => $merchant->ulid, 'payment_method' => 'account'])->assertUnprocessable();
        $this->send(['merchant' => $merchant->ulid])->assertCreated();
        $this->in($this->tenant, fn () => app(MerchantManager::class)->decide($this->owner($this->tenant), $merchant, MerchantStatus::Suspended, 'Unpaid invoices'));
        $this->send(['merchant' => $merchant->ulid])->assertUnprocessable()->assertJsonPath('message', 'Juniper Home cannot book: the account is suspended.');
        $this->send(['merchant' => $this->merchant($this->tenant, ['billing_type' => 'account'])->ulid, 'payment_method' => 'account'])->assertCreated();
    }

    public function test_the_monthly_limit_starts_again_with_the_companys_own_month(): void
    {
        $this->travelTo('2027-05-31 18:30:00'); // 23:30 in Karachi
        $this->context()->runAsPlatform(fn () => TenantFeatureOverride::query()->create(['tenant_id' => $this->tenant->id, 'feature_key' => 'monthly_shipments', 'value' => 2, 'reason' => 'Test']));
        $this->send()->assertCreated();
        $this->send()->assertCreated();
        $this->send()->assertUnprocessable();
        $this->travelTo('2027-05-31 19:01:00'); // 1 June there
        $this->send()->assertCreated();
        $this->assertSame(3, $this->in($this->tenant, fn () => Shipment::query()->count()));
    }

    public function test_editing_keeps_the_price_and_stops_at_delivery(): void
    {
        $s = $this->book($this->tenant, $this->lahore);
        $url = $this->url($this->tenant, "/app/shipments/{$s->ulid}");
        $form = ['sender_name' => 'Sana Sender', 'sender_phone' => '+92 300 5550101', 'sender_line1' => '12 Mall Road', 'sender_city' => 'Lahore', 'receiver_name' => 'New Name', 'receiver_phone' => '+92 300 5550199', 'receiver_line1' => '9 New Street', 'receiver_city' => 'Karachi',
            'destination_branch' => $this->karachi->ulid, 'expected_delivery_at' => '2027-01-05T17:00', 'total_amount' => '1', 'actual_weight' => '99'];
        $this->call_('put', $url, $form)->assertSessionHas('status');
        $now = $this->last();
        $this->assertSame(['New Name', $s->total_amount, '2.200', '2027-01-05 12:00'], [$now->receiver_name, $now->total_amount, $now->actual_weight, $now->expected_delivery_at->format('Y-m-d H:i')]);
        $this->deliver($this->tenant, $s, $this->lahore, $this->karachi);
        $this->call_('put', $url, $form)->assertSessionHas('error');
    }

    public function test_files_can_be_added_opened_and_removed(): void
    {
        Storage::fake('local');
        $s = $this->book($this->tenant, $this->lahore);
        $url = $this->url($this->tenant, "/app/shipments/{$s->ulid}/files");
        $this->call_('post', $url, ['file' => UploadedFile::fake()->create('run.php', 5)])->assertSessionHasErrors('file');
        $this->call_('post', $url, ['file' => UploadedFile::fake()->image('invoice.png')])->assertSessionHas('status');
        $file = $this->in($this->tenant, fn () => $s->attachments()->firstOrFail());
        $this->call_('get', "{$url}/{$file->ulid}")->assertOk()->assertDownload('invoice.png');
        $other = $this->book($this->tenant, $this->lahore);
        $this->call_('get', $this->url($this->tenant, "/app/shipments/{$other->ulid}/files/{$file->ulid}"))->assertNotFound();
        $this->call_('delete', "{$url}/{$file->ulid}")->assertSessionHas('status');
        $this->assertSame(0, $this->in($this->tenant, fn () => $s->attachments()->count()));
    }

    public function test_labels_have_one_barcode_per_piece(): void
    {
        $s = $this->book($this->tenant, $this->lahore, ['pieces' => [['weight' => '1'], ['weight' => '2']]]);
        $this->call_('get', $this->url($this->tenant, "/app/shipments/print/labels?s[]={$s->ulid}"))->assertOk()->assertSee("{$s->tracking_no}-01")->assertSee("{$s->tracking_no}-02");
        $this->call_('get', $this->url($this->tenant, "/app/shipments/print/airway-bills?s[]={$s->ulid}"))->assertOk()->assertSee($s->awb_no);
    }

    public function test_numbers_are_found_by_their_beginning_whether_few_or_many_match(): void
    {
        $one = $this->book($this->tenant, $this->lahore, ['order_ref' => 'WEB-77', 'pieces' => [['weight' => '1'], ['weight' => '2']]]);
        $two = $this->book($this->tenant, $this->lahore, ['order_ref' => 'WEB-78']);
        $find = fn (string $term) => $this->in($this->tenant, fn () => ShipmentFilters::query(['q' => $term], $this->owner($this->tenant))->orderBy('id')->pluck('id')->all());
        $this->assertSame([$one->id], $find($one->tracking_no));
        $this->assertSame([$two->id], $find($two->awb_no));
        $this->assertSame([$one->id], $find(' web-77 '));
        $this->assertSame([$one->id, $two->id], $find('WEB-7'));
        $this->assertSame([$one->id], $find($one->tracking_no.'-02'));
        $this->assertSame([], $find('WEB-9'));
        $this->assertSame([], $find('%7'));

        // More than are looked up one by one.
        $row = (array) DB::table('shipments')->find($one->id);
        unset($row['id']);
        foreach (array_chunk(range(1, 1005), 200) as $some) {
            DB::table('shipments')->insert(array_map(fn ($i) => [...$row, 'ulid' => (string) Str::ulid(), 'tracking_no' => "ZZ{$i}", 'awb_no' => "ZZA{$i}", 'order_ref' => "MANY-1-{$i}"], $some));
        }
        $this->assertCount(1005, $find('MANY-1'));
    }

    public function test_filters_can_be_saved_per_person(): void
    {
        $this->book($this->tenant, $this->lahore, ['cod_amount' => '700']);
        $this->book($this->tenant, $this->lahore);
        $list = $this->url($this->tenant, '/app/shipments');
        $this->call_('get', "{$list}?cod=1")->assertOk()->assertSee('1 shipment');
        $this->call_('get', "{$list}?q=receiver")->assertSee('2 shipments');
        $this->call_('get', "{$list}?q=%25")->assertSee('No shipment found'); // not a wildcard
        $this->call_('post', "{$list}/filters", ['name' => 'My evening list', 'query' => ['cod' => '1', 'evil' => 'x']])->assertRedirect("{$list}?cod=1");
        $this->call_('get', $list)->assertSee('My evening list');
        $this->signIn($this->tenant, $this->staff($this->tenant, 'administrator'))->call_('get', $list)->assertDontSee('My evening list');
    }
}
