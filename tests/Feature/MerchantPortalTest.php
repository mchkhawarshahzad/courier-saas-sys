<?php

namespace Tests\Feature;

use App\Modules\Billing\Models\TenantFeatureOverride;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\AddressBook;
use App\Modules\Merchants\MerchantDocuments;
use App\Modules\Merchants\MerchantRequests;
use App\Modules\Merchants\Models\Address;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\MerchantDocument;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Merchants\Notifications\MerchantDecision;
use App\Modules\Merchants\Notifications\PortalInvitation;
use App\Modules\Merchants\Notifications\RequestAnswered;
use App\Modules\Reports\Models\ReportExport;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\MerchantPerformance;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\Models\Import;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Operations;
use Tests\TestCase;

class MerchantPortalTest extends TestCase
{
    use Operations, RefreshDatabase;

    private Tenant $tenant;

    private Branch $lahore;

    private Merchant $merchant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['queue.default' => 'sync']);
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->lahore = $this->branch($this->tenant, 'LHE');
        $this->branch($this->tenant, 'KHI', 'Karachi');
        $this->rates($this->tenant);
        $this->merchant = $this->merchant($this->tenant, ['billing_type' => 'account']);
        $this->user = $this->portalUser($this->tenant, $this->merchant);
    }

    private function send(string $method, string $path, array $data = [])
    {
        return $this->call_($method, $this->url($this->tenant, $path), $data);
    }

    private function place(?User $user = null, array $change = []): Address
    {
        $user ??= $this->user;

        return $this->in($this->tenant, fn () => app(AddressBook::class)->save($user, null, [...BookingRules::senderFrom($user->merchant), 'label' => 'Main store', 'kind' => 'store', 'is_default' => true, ...$change]));
    }

    private function bookFor(?User $user = null): Shipment
    {
        return $this->book($this->tenant, $this->lahore, ['payment_method' => 'account', 'origin_branch' => null], $user ?? $this->user);
    }

    private function application(array $change = []): array
    {
        return ['business_name' => 'Marigold Crafts', 'contact_name' => 'Iris Okoye', 'phone' => '+92 300 4445556', 'email' => 'iris@marigold.example', 'line1' => '8 Kiln Street', 'city' => 'Lahore', 'country' => 'PK', 'monthly_volume' => '51-300', 'terms' => '1', ...$change];
    }

    public function test_from_application_to_first_booking(): void
    {
        $this->send('post', '/merchants', $this->application(['terms' => null]))->assertSessionHasErrors('terms');
        $answer = $this->send('post', '/merchants', $this->application())->assertRedirect()->headers->get('Location');
        $this->assertSame($answer, $this->send('post', '/merchants', $this->application(['business_name' => 'Again']))->headers->get('Location'));
        $merchant = $this->in($this->tenant, fn () => Merchant::query()->where('business_name', 'Marigold Crafts')->sole());
        $this->assertSame('pending', $merchant->status->value);
        $this->assertSame(0, $this->in($this->tenant, fn () => Merchant::query()->where('business_name', 'Again')->count()));

        $user = $this->in($this->tenant, fn () => User::query()->where('merchant_id', $merchant->id)->sole());
        $link = null;
        Notification::assertSentTo($user, PortalInvitation::class, function ($mail) use ($user, &$link) {
            $link = $this->in($this->tenant, fn () => $mail->toMail($user))->actionUrl;

            return true;
        });
        $this->send('get', '/merchant')->assertRedirect($this->url($this->tenant, '/merchant/login'));
        $this->call_('post', $link, ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])->assertRedirect();

        // Waiting: documents yes, booking no.
        $this->signIn($this->tenant, $user);
        $this->send('get', '/merchant')->assertOk()->assertSee('We are checking your application');
        $this->send('postJson', '/merchant/book', [...$this->bookingInput($this->tenant, $this->lahore), 'operation_id' => (string) Str::uuid()])->assertUnprocessable();
        $this->send('post', '/merchant/business/documents', ['type' => 'registration', 'file' => UploadedFile::fake()->create('evil.php', 4, 'application/x-php')])->assertSessionHasErrors('file');
        $this->send('post', '/merchant/business/documents', ['type' => 'registration', 'file' => UploadedFile::fake()->image('paper.jpg')])->assertSessionHasNoErrors();
        $document = $this->in($this->tenant, fn () => MerchantDocument::query()->sole());

        // The company reads the document and approves.
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $page = "/app/merchants/{$merchant->ulid}";
        $this->send('get', $page)->assertOk()->assertSee('paper.jpg')->assertSee('51 to 300');
        $this->send('get', "{$page}/documents/{$document->ulid}")->assertOk();
        $this->send('put', "{$page}/documents/{$document->ulid}", ['accepted' => '0'])->assertSessionHasErrors('note');
        $this->send('put', "{$page}/documents/{$document->ulid}", ['accepted' => '1'])->assertSessionHasNoErrors();
        $this->send('put', "{$page}/status", ['status' => 'active'])->assertSessionHasNoErrors();
        $this->assertSame('active', $merchant->refresh()->status->value);
        Notification::assertSentTo($user, MerchantDecision::class);

        $this->signIn($this->tenant, $user);
        $this->send('get', '/merchant')->assertOk()->assertSee('No shipments yet');
        $place = $this->in($this->tenant, fn () => Address::query()->ownedBy($user)->sole());
        $url = $this->send('postJson', '/merchant/book', [...collect($this->bookingInput($this->tenant, $this->lahore, ['cod_amount' => '900']))->except('origin_branch')->all(), 'address' => $place->ulid, 'operation_id' => (string) Str::uuid()])->assertCreated()->json('url');
        $this->call_('get', $url)->assertOk()->assertSee('8 Kiln Street');
        $this->send('delete', "/merchant/business/documents/{$document->ulid}")->assertSessionHas('error'); // accepted documents stay
    }

    public function test_the_merchant_limit_counts_at_approval(): void
    {
        $this->context()->runAsPlatform(fn () => TenantFeatureOverride::create(['tenant_id' => $this->tenant->id, 'feature_key' => 'merchants', 'value' => 1, 'reason' => 'test']));
        $this->send('post', '/merchants', $this->application())->assertRedirect();
        $merchant = $this->in($this->tenant, fn () => Merchant::query()->where('status', 'pending')->sole());
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $this->send('put', "/app/merchants/{$merchant->ulid}/status", ['status' => 'active'])->assertSessionHas('error');
        $this->assertSame('pending', $merchant->refresh()->status->value);
    }

    public function test_people_stay_in_their_own_area(): void
    {
        $this->signIn($this->tenant, $this->user);
        $this->send('get', '/app')->assertRedirect('/merchant');
        $this->send('get', '/app/staff')->assertRedirect('/merchant');
        $this->send('get', '/account')->assertRedirect('/merchant');
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $this->assertTrue($this->send('get', '/merchant')->isRedirect());
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->send('post', '/app/login', ['email' => $this->user->email, 'password' => self::PASSWORD])->assertSessionHasErrors();
        $this->send('post', '/merchant/login', ['email' => $this->owner($this->tenant)->email, 'password' => self::PASSWORD])->assertSessionHasErrors();
    }

    public function test_one_merchant_never_sees_another(): void
    {
        $other = $this->portalUser($this->tenant, $this->merchant($this->tenant, ['business_name' => 'Bright Books', 'billing_type' => 'account']), 'merchant_admin', 'Leo Hart');
        $theirs = $this->bookFor($other);
        $address = $this->place($other);
        $request = $this->in($this->tenant, fn () => app(MerchantRequests::class)->ask($other, 'cancellation', [$theirs->ulid], ['reason' => 'x']));
        $document = $this->in($this->tenant, fn () => app(MerchantDocuments::class)->upload($other, 'tax', UploadedFile::fake()->image('a.jpg')));
        $document = $this->in($this->tenant, fn () => MerchantDocument::query()->sole());
        $mine = $this->bookFor();
        $this->signIn($this->tenant, $this->user);

        foreach (["/merchant/shipments/{$theirs->ulid}", "/merchant/shipments/print/labels?s[]={$theirs->ulid}", "/merchant/shipments/print/airway-bills?s[]={$theirs->ulid}", "/merchant/places/{$address->ulid}", "/merchant/business/documents/{$document->ulid}", "/merchant/requests/new/cancellation?s={$theirs->ulid}"] as $path) {
            $this->send('get', $path)->assertNotFound();
        }

        $this->send('post', "/merchant/requests/{$request->ulid}/withdraw")->assertNotFound();
        $this->send('put', "/merchant/team/{$other->ulid}/active", ['active' => '0'])->assertNotFound();
        $this->send('post', '/merchant/requests/new/cancellation', ['shipments' => [$theirs->ulid], 'reason' => 'x'])->assertSessionHas('error');
        $this->send('get', '/merchant/shipments')->assertSee($mine->tracking_no)->assertDontSee($theirs->tracking_no);
        $this->send('get', "/merchant/search?q={$theirs->tracking_no}")->assertExactJson([]);
        $this->send('get', '/merchant/reports/booking')->assertSee($mine->tracking_no)->assertDontSee($theirs->tracking_no);
        $this->send('get', '/merchant/reports/merchants')->assertNotFound(); // compares merchants: for the company
        $this->send('get', '/merchant/reports/branches')->assertNotFound();
        $this->send('get', '/merchant/requests')->assertDontSee($theirs->tracking_no);
    }

    public function test_an_employee_has_fewer_rights(): void
    {
        $employee = $this->in($this->tenant, fn () => Role::query()->where('audience', 'merchant')->where('key', '!=', 'merchant_admin')->value('key'));
        $this->signIn($this->tenant, $this->portalUser($this->tenant, $this->merchant, $employee, 'Leo Hart'));

        foreach (['/merchant' => 200, '/merchant/shipments' => 200, '/merchant/book' => 200, '/merchant/team' => 403, '/merchant/business' => 403, '/merchant/reports' => 403] as $path => $status) {
            $this->send('get', $path)->assertStatus($status);
        }
    }

    public function test_the_administrator_manages_the_team(): void
    {
        $this->signIn($this->tenant, $this->user);
        $roles = $this->in($this->tenant, fn () => Role::query()->get()->pluck('ulid', 'key'));
        $invite = ['name' => 'Leo Hart', 'email' => 'leo@juniper.example'];
        $this->send('post', '/merchant/team', [...$invite, 'role' => $roles['owner'] ?? $roles->first()])->assertSessionHas('error'); // a staff role
        $this->send('post', '/merchant/team', [...$invite, 'role' => $roles['merchant_admin']])->assertSessionMissing('error')->assertSessionHasNoErrors();
        $this->send('post', '/merchant/team', [...$invite, 'role' => $roles['merchant_admin']])->assertSessionHasErrors('email');
        $leo = $this->in($this->tenant, fn () => User::query()->where('email', 'leo@juniper.example')->sole());
        $this->assertSame([$this->merchant->id, 'merchant'], [$leo->merchant_id, $leo->type->value]);
        $this->send('put', "/merchant/team/{$leo->ulid}/active", ['active' => '0'])->assertSessionMissing('error');
        $this->send('put', "/merchant/team/{$this->user->ulid}/active", ['active' => '0'])->assertSessionHas('error');
    }

    public function test_bulk_booking_is_all_or_nothing(): void
    {
        $place = $this->place();
        $this->signIn($this->tenant, $this->user);
        $row = ['name' => 'Rafiq', 'phone' => '+92 300 5550101', 'line1' => '12 Mall Road', 'city' => 'Karachi', 'weight' => '2'];
        $input = ['operation_id' => (string) Str::uuid(), 'address' => $place->ulid, 'service' => $this->in($this->tenant, fn () => ServiceType::query()->where('code', 'STD')->value('ulid')), 'payment_method' => 'account', 'rows' => [$row, [...$row, 'weight' => 'x', 'city' => '']]];
        $this->send('postJson', '/merchant/bulk', $input)->assertUnprocessable()->assertJsonValidationErrors(['rows.1.weight', 'rows.1.city']);
        $this->assertSame(0, $this->in($this->tenant, fn () => Shipment::query()->count()));

        $input['rows'][1] = [...$row, 'cod_amount' => '1200', 'order_ref' => 'A-2'];
        $first = $this->send('postJson', '/merchant/bulk', $input)->assertCreated()->json();
        $this->assertSame($first, $this->send('postJson', '/merchant/bulk', $input)->assertCreated()->json());
        $this->assertSame(2, $this->in($this->tenant, fn () => Shipment::query()->where('merchant_id', $this->merchant->id)->where('source', 'portal')->count()));
        $this->call_('get', $first['labels'])->assertOk();
        $this->send('postJson', '/merchant/bulk', [...$input, 'rows' => array_fill(0, 101, $row)])->assertJsonValidationErrors('rows');
        $this->send('postJson', '/merchant/bulk', [...$input, 'operation_id' => (string) Str::uuid(), 'address' => strtolower((string) Str::ulid())])->assertUnprocessable();
    }

    public function test_requests_move_the_shipment(): void
    {
        $place = $this->place();
        [$a, $b, $c] = [$this->bookFor(), $this->bookFor(), $this->bookFor()];
        $this->signIn($this->tenant, $this->user);
        $tomorrow = now($this->tenant->timezone)->addDay()->toDateString();
        $this->send('post', '/merchant/requests/new/pickup', ['address' => $place->ulid, 'wanted_date' => '2020-01-01', 'parcels' => 2])->assertSessionHasErrors('wanted_date');
        $this->send('post', '/merchant/requests/new/pickup', ['address' => $place->ulid, 'wanted_date' => $tomorrow])->assertSessionHasErrors('parcels');
        $this->send('post', '/merchant/requests/new/pickup', ['address' => $place->ulid, 'wanted_date' => $tomorrow, 'shipments' => [$a->ulid, $b->ulid]])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->send('post', '/merchant/requests/new/pickup', ['address' => $place->ulid, 'wanted_date' => $tomorrow, 'shipments' => [$a->ulid]])->assertSessionHas('error');
        $this->send('post', '/merchant/requests/new/cancellation', ['shipments' => [$c->ulid], 'reason' => 'Ordered twice'])->assertSessionMissing('error');
        $this->send('post', '/merchant/requests/new/return', ['shipments' => [$c->ulid], 'reason' => 'x'])->assertSessionHas('error'); // not on its way yet
        [$pickup, $cancel] = $this->in($this->tenant, fn () => ShipmentRequest::query()->oldest('id')->get()->all());

        $this->signIn($this->tenant, $this->staff($this->tenant, 'auditor'));
        $this->send('post', "/app/requests/{$cancel->ulid}", ['decision' => 'accept'])->assertSessionHas('error');
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $this->send('get', '/app/requests')->assertOk()->assertSee('Ordered twice')->assertSee($a->tracking_no);
        $this->send('post', "/app/requests/{$pickup->ulid}", ['decision' => 'accept'])->assertSessionMissing('error');
        $this->send('post', "/app/requests/{$cancel->ulid}", ['decision' => 'decline'])->assertSessionHasErrors('reply');
        $this->send('post', "/app/requests/{$cancel->ulid}", ['decision' => 'accept'])->assertSessionMissing('error');
        $this->send('post', "/app/requests/{$cancel->ulid}", ['decision' => 'accept'])->assertSessionHas('error'); // answered already
        $this->assertSame(['pickup_requested', 'pickup_requested', 'cancelled'], $this->in($this->tenant, fn () => Shipment::query()->oldest('id')->pluck('status')->all()));
        $this->assertSame(['accepted', 'done'], $this->in($this->tenant, fn () => ShipmentRequest::query()->oldest('id')->pluck('status')->all()));
        Notification::assertSentToTimes($this->user, RequestAnswered::class, 2);
        $this->send('post', "/app/requests/{$pickup->ulid}", ['decision' => 'complete'])->assertSessionMissing('error');
    }

    public function test_a_file_books_for_this_merchant_only(): void
    {
        $place = $this->place();
        $this->signIn($this->tenant, $this->user);
        $file = fn (string $csv) => $this->send('post', '/merchant/imports', ['file' => UploadedFile::fake()->createWithContent('orders.csv', $csv), 'address' => $place->ulid])->assertSessionHasNoErrors()->assertRedirect();
        $last = fn () => $this->in($this->tenant, fn () => Import::query()->latest('id')->firstOrFail());
        $file("receiver_name,receiver_phone,receiver_address,receiver_city,service,weight_kg,freight\nAli,+92 300 1111111,1 Road,Karachi,STD,0.5,1\n");
        $this->send('get', "/merchant/imports/{$last()->ulid}")->assertDontSee('Book 1 shipment'); // prices are for the company to set
        $csv = "receiver_name,receiver_phone,receiver_address,receiver_city,service,weight_kg\nAli,+92 300 1111111,1 Road,Karachi,STD,0.5\n";
        $file($csv);
        $import = $last();
        $this->send('get', "/merchant/imports/{$import->ulid}")->assertOk()->assertSee('Book 1 shipment');
        $this->send('post', "/merchant/imports/{$import->ulid}/confirm")->assertSessionMissing('error');
        $shipment = $this->in($this->tenant, fn () => Shipment::query()->sole());
        $this->assertSame([$this->merchant->id, 'import', '249.4000', $place->name], [$shipment->merchant_id, $shipment->source, (string) $shipment->total_amount, $shipment->sender_name]); // the rate, not the file, sets the price

        $this->signIn($this->tenant, $this->portalUser($this->tenant, $this->merchant($this->tenant, ['business_name' => 'Bright Books']), 'merchant_admin', 'Leo Hart'));
        $this->send('get', "/merchant/imports/{$import->ulid}")->assertNotFound();
        $this->send('get', '/merchant/imports/template')->assertOk();
    }

    public function test_reports_and_exports(): void
    {
        $this->bookFor();
        $this->signIn($this->tenant, $this->user);
        $this->send('get', '/merchant/reports')->assertOk()->assertDontSee('Merchant performance');
        $this->send('post', '/merchant/reports/booking/export', ['format' => 'csv'])->assertRedirect();
        $export = $this->in($this->tenant, fn () => ReportExport::query()->sole());
        $this->assertStringContainsString('TRK', $this->send('get', "/merchant/reports/exports/{$export->ulid}")->assertOk()->streamedContent());
        $this->signIn($this->tenant, $this->portalUser($this->tenant, $this->merchant, 'merchant_admin', 'Leo Hart'));
        $this->send('get', "/merchant/reports/exports/{$export->ulid}")->assertNotFound(); // a colleague's file

        $this->signIn($this->tenant, $this->owner($this->tenant));
        $karachi = $this->in($this->tenant, fn () => Branch::query()->where('code', 'KHI')->sole());
        $this->deliver($this->tenant, $this->bookFor(), $this->lahore, $karachi);
        $this->send('get', '/app/reports/merchants')->assertOk()->assertSee('Juniper Home');
        $rows = $this->in($this->tenant, fn () => [...app(MerchantPerformance::class)->rows(ReportFilters::make($this->owner($this->tenant), []))]);
        $this->assertCount(1, $rows);
        $this->assertSame([2, 1, 1, 0], [(int) $rows[0]['booked'], (int) $rows[0]['delivered'], (int) $rows[0]['open'], (int) $rows[0]['returned']]);
    }

    public function test_a_suspended_merchant_can_look_but_not_book(): void
    {
        $shipment = $this->bookFor();
        $place = $this->place();
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $this->send('put', "/app/merchants/{$this->merchant->ulid}/status", ['status' => 'suspended', 'reason' => 'Unpaid'])->assertSessionHasNoErrors();
        $this->signIn($this->tenant, $this->user);
        $this->send('get', '/merchant')->assertOk()->assertSee('Your account is on hold');
        $this->send('get', "/merchant/shipments/{$shipment->ulid}")->assertOk();
        $this->send('postJson', '/merchant/book', [...$this->bookingInput($this->tenant, $this->lahore, ['payment_method' => 'account']), 'address' => $place->ulid, 'operation_id' => (string) Str::uuid()])->assertUnprocessable();
        $this->send('post', '/merchant/requests/new/cancellation', ['shipments' => [$shipment->ulid], 'reason' => 'x'])->assertForbidden();
    }
}
