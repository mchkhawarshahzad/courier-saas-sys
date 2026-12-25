<?php

namespace Tests\Feature;

use App\Modules\Billing\Models\TenantFeatureOverride;
use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\DeliveryCodes;
use App\Modules\Dispatch\Dispatcher;
use App\Modules\Dispatch\Models\DeliveryAttempt;
use App\Modules\Dispatch\Models\DeliverySettings;
use App\Modules\Dispatch\Models\ProofOfDelivery;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\RiderApp\Fcm;
use App\Modules\RiderApp\Models\RiderAction;
use App\Modules\RiderApp\Models\RiderDevice;
use App\Modules\RiderApp\Models\RiderLocation;
use App\Modules\RiderApp\Models\RiderUpload;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\RiderManager;
use App\Modules\Shipments\Models\ShipmentEvent;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Phone;
use Tests\TestCase;

class RiderAppTest extends TestCase
{
    use Phone, RefreshDatabase;

    private Tenant $a;

    private Branch $branch;

    private Rider $rider;

    private Merchant $merchant;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('tenancy.disk'));
        Carbon::setTestNow('2026-06-15 13:00:00'); // 18:00 in Lahore
        $this->platformReady();
        $this->a = $this->tenant('alpha');
        $this->branch = $this->branch($this->a, 'LHE');
        $this->rates($this->a);
        $this->rider = $this->rider($this->a, $this->branch);
        $this->merchant = $this->merchant($this->a, ['billing_type' => 'account']);
    }

    private function codParcel(string $amount = '1500', array $more = [])
    {
        return $this->ready($this->a, $this->branch, ['merchant' => $this->merchant->ulid, 'payment_method' => 'account', 'cod_amount' => $amount, ...$more]);
    }

    /** The whole day of one rider, worked in after the connection came back in the evening, and then sent again. */
    public function test_a_day_without_a_connection_arrives_complete_and_once(): void
    {
        $t = $this->a;
        $this->in($t, fn () => DeliverySettings::current()->update(['needs_signature' => true, 'needs_photo' => true, 'needs_position' => true]));
        [$one, $two, $three] = [$this->codParcel(), $this->codParcel('0', ['pieces' => [['weight' => '1'], ['weight' => '1']]]), $this->codParcel('700')];
        $pickup = $this->book($t, $this->branch, ['merchant' => $this->merchant->ulid, 'payment_method' => 'account', 'pickup_date' => now($t->timezone)->toDateString()]);
        $run = $this->assignTo($t, $this->rider, $one, $two, $three, $pickup);
        $this->phoneOf($t, $this->rider);
        $work = $this->api($t, 'get', '/work')->assertOk();
        $this->assertCount(4, $work->json('runs.0.stops'));
        $stops = collect($work->json('runs.0.stops'))->keyBy('number');
        $this->assertSame('1500.0000', $stops[$one->tracking_no]['due']['total']);
        $start = now()->subHours(9);
        $at = fn (int $minutes) => $start->copy()->addMinutes($minutes);
        $place = ['latitude' => '31.5204000', 'longitude' => '74.3587000'];
        $code = fn ($shipment) => collect($stops[$shipment->tracking_no]['pieces'])->pluck('code');
        $files = fn () => ['signature' => $this->upload($t, 'signature'), 'photo' => $this->upload($t, 'photo')];

        $day = [
            $this->act('duty.in', $place, $at(0)),
            ...$code($one)->merge($code($two))->merge($code($three))->values()->map(fn ($c, $i) => $this->act('run.load', ['run' => $run->ulid, 'code' => $c], $at(5 + $i)))->all(),
            $this->act('run.start', ['run' => $run->ulid, 'stops' => $stops->pluck('id')->values()->all()], $at(20)),
            $this->act('stop.deliver', ['stop' => $stops[$one->tracking_no]['id'], 'recipient' => 'Rafiq', 'collected' => '1500', ...$files(), ...$place], $at(60)),
            $this->act('break.start', [], $at(90)), $this->act('break.end', [], $at(110)),
            $this->act('stop.deliver', ['stop' => $stops[$two->tracking_no]['id'], 'recipient' => 'Sana', 'relation' => 'family', ...$files(), ...$place], $at(150)),
            $this->act('stop.fail', ['stop' => $stops[$three->tracking_no]['id'], 'reason' => 'unavailable', 'note' => 'Gate locked', ...$place], $at(200)),
            $this->act('stop.collect', ['stop' => $stops[$pickup->tracking_no]['id'], 'code' => $code($pickup)[0], ...$place], $at(260)),
        ];
        $this->assertAll('done', $this->send($t, $day));

        $check = function () use ($t, $one, $two, $three, $pickup, $at, $run) {
            $this->in($t, function () use ($one, $two, $three, $pickup, $at, $run) {
                $this->assertSame(['delivered', 'delivered', 'delivery_attempted', 'picked_up'], collect([$one, $two, $three, $pickup])->map(fn ($s) => $s->fresh()->status)->all());
                $this->assertSame('started', $run->fresh()->status);
                $this->assertTrue($run->fresh()->started_at->equalTo($at(20)));
                $proof = ProofOfDelivery::query()->where('shipment_id', $one->id)->sole();
                $this->assertTrue($proof->delivered_at->equalTo($at(60)));
                $this->assertNotNull($proof->signature_file_id);
                $this->assertNotNull($proof->photo_file_id);
                $this->assertTrue(ShipmentEvent::query()->where('shipment_id', $one->id)->where('to_status', 'delivered')->sole()->occurred_at->equalTo($at(60)));
                $this->assertSame(4, DeliveryAttempt::query()->count());
                $this->assertSame(2, ProofOfDelivery::query()->count());
                $this->assertSame('1500.0000', CashCollection::query()->sole()->amount);
                $this->assertSame(4, StoredFile::query()->where('kind', 'proofs')->count());
                $this->assertTrue($this->rider->duty()->sole()->checked_in_at->equalTo($at(0)));
            });
            $this->assertHolds(['rider_cash' => '1500.00'], $t);
            $this->assertChain($t, $one);
            $this->assertChain($t, $pickup);
        };
        $check();
        $entries = DB::table('journal_entries')->count();

        // The answer never reached the phone: it sends everything again, once with other UUIDs in another case.
        $this->assertAll('done', $this->send($t, $day));
        $this->assertAll('done', $this->send($t, array_map(fn ($a) => [...$a, 'uuid' => strtoupper($a['uuid'])], $day)));
        // Even without the record of the action, the delivery itself knows its operation.
        $this->in($t, fn () => RiderAction::query()->toBase()->delete());
        $this->assertAll('done', $this->send($t, $day));
        $this->assertSame($entries, DB::table('journal_entries')->count());
        $check();

        $this->scanIn($t, $this->branch, $three);
        $this->scanIn($t, $this->branch, $pickup);
        $this->assertAll('done', $this->send($t, [$this->act('run.finish', ['run' => $run->ulid]), $this->act('duty.out')]));
        $history = $this->api($t, 'get', '/history')->assertOk();
        $this->assertCount(4, $history->json('items'));
        $first = collect($history->json('items'))->firstWhere('number', $one->tracking_no);
        $this->assertSame('PKR 1,500.00', $first['collected']);
        $this->api($t, 'get', "/history/{$first['id']}/photo")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertCount(1, $this->api($t, 'get', "/history?q={$one->tracking_no}")->json('items'));
    }

    public function test_a_wrong_clock_does_no_harm(): void
    {
        $this->phoneOf($this->a, $this->rider);
        $wrong = now()->subYears(3);
        $this->assertAll('done', $this->send($this->a, [$this->act('duty.in', [], $wrong->copy()->subHours(2))], clock: $wrong));
        $this->in($this->a, fn () => $this->assertTrue($this->rider->duty()->sole()->checked_in_at->equalTo(now()->subHours(2))));
        // In the future, and before the step that came first.
        $this->assertAll('done', $this->send($this->a, [$this->act('break.start', [], now()->addDays(2))]));
        $this->assertAll('done', $this->send($this->a, [$this->act('break.end', [], now()->subDays(2))]));
        $this->in($this->a, fn () => $this->assertTrue(RiderAction::query()->latest('id')->first()->happened_at->equalTo(now())));
    }

    public function test_what_no_longer_fits_waits_for_staff_with_its_files_and_its_cash(): void
    {
        $t = $this->a;
        $shipment = $this->codParcel();
        $run = $this->sendOut($t, $this->rider, $shipment);
        $stop = $this->stopOf($t, $shipment);
        $this->phoneOf($t, $this->rider);
        // Meanwhile the branch took the parcel back.
        $this->scanIn($t, $this->branch, $shipment);
        $photo = $this->upload($t, 'photo');
        $data = ['stop' => $stop->ulid, 'recipient' => 'Rafiq', 'collected' => '1500', 'photo' => $photo];
        $delivery = $this->act('stop.deliver', $data);
        $result = $this->send($t, [$delivery, $this->act('duty.in')]);
        $this->assertSame(['refused', 'done'], array_column($result->json('results'), 'status'), 'One refusal does not stop the rest.');
        $this->assertStringContainsString('closed or not loaded', $result->json('results.0.message'));
        $this->assertSame('refused', $this->send($t, [$delivery])->json('results.0.status'));
        $this->assertHolds(['rider_cash' => '0.00'], $t);
        $message = $this->in($t, fn () => RiderAction::query()->where('status', 'refused')->sole());
        $this->assertSame($delivery['uuid'], $this->api($t, 'get', '/work')->json('notices.0.uuid'));

        $officer = $this->staff($t, 'dispatch_officer');
        $this->assign($t, $officer, [$this->branch->ulid => 'branch']);
        $this->signIn($t, $officer);
        $this->call_('get', $this->url($t, '/app/app-messages'))->assertOk()->assertSee('closed or not loaded')->assertSee('1500')->assertSee($shipment->tracking_no);
        $this->call_('get', $this->url($t, "/app/app-messages/{$message->ulid}/photo"))->assertOk();
        $this->call_('get', $this->url($t, "/app/app-messages/{$message->ulid}/signature"))->assertNotFound();
        // Nothing has changed yet, so trying again is refused as well and stays in the list.
        $this->call_('post', $this->url($t, "/app/app-messages/{$message->ulid}/retry"))->assertSessionHas('error');
        $this->assertSame('refused', $this->in($t, fn () => $message->fresh()->status));
        $this->call_('post', $this->url($t, "/app/app-messages/{$message->ulid}/settle"), ['note' => ''])->assertSessionHasErrors('note');
        $this->call_('post', $this->url($t, "/app/app-messages/{$message->ulid}/settle"), ['note' => 'Entered at the counter'])->assertSessionHas('status');
        $this->call_('post', $this->url($t, "/app/app-messages/{$message->ulid}/settle"), ['note' => 'Again'])->assertSessionHas('error');
        $this->call_('get', $this->url($t, '/app/app-messages?view=settled'))->assertSee('Entered at the counter');
        $this->assertSame('Entered at the counter', $this->api($t, 'get', '/work')->json('notices.0.answer'));

        // A person of another branch sees none of it.
        $other = $this->staff($t, 'dispatch_officer', 'Far Away');
        $this->assign($t, $other, [$this->branch($t, 'KHI', 'Karachi')->ulid => 'branch']);
        $this->signIn($t, $other);
        $this->call_('get', $this->url($t, '/app/app-messages?view=settled'))->assertOk()->assertDontSee($shipment->tracking_no);
        $this->call_('get', $this->url($t, "/app/app-messages/{$message->ulid}/photo"))->assertNotFound();
        $this->call_('get', $this->url($t, "/app/riders/{$this->rider->ulid}/way"))->assertNotFound();
    }

    public function test_staff_can_record_a_refused_action_with_the_time_it_happened(): void
    {
        $t = $this->a;
        $shipment = $this->codParcel();
        $this->sendOut($t, $this->rider, $shipment);
        $this->phoneOf($t, $this->rider);
        // The company raised the amount to collect by mistake while the rider had no connection.
        $this->in($t, fn () => DB::table('shipments')->where('id', $shipment->id)->update(['cod_amount' => '1600']));
        Carbon::setTestNow(now()->addHour());
        $done = now()->subMinutes(30);
        $this->send($t, [$this->act('stop.deliver', ['stop' => $this->stopOf($t, $shipment)->ulid, 'recipient' => 'Rafiq', 'collected' => '1500'], $done)]);
        $this->in($t, fn () => DB::table('shipments')->where('id', $shipment->id)->update(['cod_amount' => '1500']));
        $message = $this->in($t, fn () => RiderAction::query()->sole());
        $this->assertStringContainsString('1,600.00', $message->message);
        $this->signIn($t, $this->owner($t));
        Carbon::setTestNow(now()->addHours(3));
        $this->call_('post', $this->url($t, "/app/app-messages/{$message->ulid}/retry"))->assertSessionHas('status');
        $this->in($t, function () use ($done, $message) {
            $this->assertTrue(ProofOfDelivery::query()->sole()->delivered_at->equalTo($done));
            $this->assertSame('done', $message->fresh()->status);
        });
        $this->assertHolds(['rider_cash' => '1500.00'], $t);
        $this->call_('post', $this->url($t, "/app/app-messages/{$message->ulid}/retry"))->assertSessionHas('error');
        $this->assertHolds(['rider_cash' => '1500.00'], $t);
    }

    public function test_the_same_rules_hold_as_on_the_web_and_an_attended_mistake_is_not_kept(): void
    {
        $t = $this->a;
        $shipment = $this->codParcel();
        $this->sendOut($t, $this->rider, $shipment);
        $this->in($t, fn () => DeliverySettings::current()->update(['needs_photo' => true, 'needs_code' => true]));
        $this->phoneOf($t, $this->rider);
        $data = ['stop' => $this->stopOf($t, $shipment)->ulid, 'recipient' => 'Rafiq', 'collected' => '1500'];
        $try = fn (array $more) => $this->send($t, [$this->act('stop.deliver', [...$data, ...$more])], attended: true)->json('results.0');
        $this->assertStringContainsString('photo', $try([])['message']);
        $photo = $this->upload($t, 'photo');
        $this->assertStringContainsString('code', $try(['photo' => $photo])['message']);
        $this->assertStringContainsString('no valid code', $try(['photo' => $photo, 'code' => '123456'])['message']);
        $code = $this->in($t, fn () => app(DeliveryCodes::class)->issue($shipment->fresh()));
        $this->assertStringContainsString('Tries left: 4', $try(['photo' => $photo, 'code' => $code === '111111' ? '222222' : '111111'])['message']);
        $this->assertStringContainsString('1,500.00', $try(['photo' => $photo, 'code' => $code, 'collected' => '1400'])['message']);
        $this->assertSame('missing', $try(['photo' => (string) Str::uuid(), 'code' => $code])['status'], 'A file that has not arrived is asked for again.');
        $this->assertSame('refused', $try(['recipient' => '', 'photo' => $photo])['status']);
        $this->in($t, fn () => $this->assertSame(0, RiderAction::query()->count()));
        $this->assertSame('done', $try(['photo' => $photo, 'code' => $code])['status']);
        // A photo proves one delivery only.
        $second = $this->codParcel();
        $this->sendOut($t, $this->rider, $second);
        $data['stop'] = $this->stopOf($t, $second)->ulid;
        $this->assertStringContainsString('another delivery', $try(['photo' => $photo])['message']);
    }

    public function test_an_upload_that_is_repeated_makes_one_file(): void
    {
        $this->phoneOf($this->a, $this->rider);
        $file = fn () => UploadedFile::fake()->image('p.jpg', 50, 50);
        $uuid = (string) Str::uuid();
        $this->api($this->a, 'post', '/uploads', ['uuid' => $uuid, 'kind' => 'photo', 'file' => $file()])->assertNoContent();
        $this->api($this->a, 'post', '/uploads', ['uuid' => $uuid, 'kind' => 'photo', 'file' => $file()])->assertNoContent();
        $this->api($this->a, 'post', '/uploads', ['uuid' => (string) Str::uuid(), 'kind' => 'photo', 'file' => UploadedFile::fake()->create('x.php', 5, 'text/x-php')])->assertStatus(422);
        $this->in($this->a, fn () => $this->assertSame([1, 1], [RiderUpload::query()->count(), StoredFile::query()->where('kind', 'proofs')->count()]));

        // Never used: it goes after two weeks, but not while staff still have to decide about its delivery.
        $kept = $this->upload($this->a, 'photo');
        $this->send($this->a, [$this->act('stop.deliver', ['stop' => str_repeat('0', 26), 'recipient' => 'X', 'photo' => $kept])]);
        $this->travel(15)->days();
        $this->artisan('rider-app:prune')->assertSuccessful();
        $this->in($this->a, fn () => $this->assertSame([$kept], RiderUpload::query()->pluck('uuid')->all()));
        $this->assertCount(1, Storage::disk(config('tenancy.disk'))->allFiles("tenants/{$this->a->ulid}/proofs"));
    }

    public function test_a_position_is_kept_only_during_a_shift_and_never_in_a_break(): void
    {
        $t = $this->a;
        $this->phoneOf($t, $this->rider);
        $t0 = now()->subHours(5);
        $point = fn (int $minutes) => ['at' => $t0->copy()->addMinutes($minutes)->toIso8601String(), 'latitude' => 31.5, 'longitude' => 74.3 + $minutes / 1000, 'accuracy' => 12.4];
        $points = fn (array $at) => $this->api($t, 'post', '/positions', ['clock' => now()->toIso8601String(), 'points' => array_map($point, $at)])->assertOk()->json('kept');
        $this->assertSame(0, $points([0, 10]), 'Off duty nobody is followed.');
        $this->send($t, [$this->act('duty.in', [], $t0->copy()->addMinutes(20)), $this->act('break.start', [], $t0->copy()->addMinutes(60)), $this->act('break.end', [], $t0->copy()->addMinutes(90)), $this->act('duty.out', [], $t0->copy()->addMinutes(200))]);
        $this->assertSame(4, $points([5, 20, 40, 70, 89, 91, 200, 230, 9000]));
        $points([20, 40, 91, 200]);
        $this->in($t, function () use ($t0) {
            $this->assertSame(4, RiderLocation::query()->count());
            $this->assertTrue($this->rider->fresh()->last_seen_at->equalTo($t0->copy()->addMinutes(200)));
        });
        $points([40]); // An older one does not move the rider back on the live map.
        $this->in($t, fn () => $this->assertTrue($this->rider->fresh()->last_seen_at->equalTo($t0->copy()->addMinutes(200))));
        $this->signIn($t, $this->owner($t));
        $this->call_('get', $this->url($t, "/app/riders/{$this->rider->ulid}/way"))->assertOk()->assertSee('data-way-map', false);
        $this->travel(31)->days();
        $this->artisan('rider-app:prune')->assertSuccessful();
        $this->in($t, fn () => $this->assertSame(0, RiderLocation::query()->count()));
    }

    public function test_parcels_added_while_the_phone_was_offline_do_not_stop_the_day(): void
    {
        $t = $this->a;
        [$known, $late] = [$this->codParcel(), $this->codParcel()];
        $run = $this->assignTo($t, $this->rider, $known);
        $this->phoneOf($t, $this->rider);
        $stop = $this->api($t, 'get', '/work')->json('runs.0.stops.0');
        $this->assignTo($t, $this->rider, $late);
        $this->assertAll('done', $this->send($t, [
            $this->act('run.load', ['run' => $run->ulid, 'code' => $stop['pieces'][0]['code']]), $this->act('run.start', ['run' => $run->ulid, 'stops' => [$stop['id']]]),
        ]));
        $this->in($t, function () use ($t, $late) {
            $this->assertSame('dropped', $late->fresh()->load('stops')->stops->last()->status ?? null);
            $this->assertTrue(app(Dispatcher::class)->waiting($this->owner($t), 'delivery')->whereKey($late->id)->exists(), 'It waits for a rider again.');
        });
    }

    public function test_the_token_is_a_secret_that_staff_can_take_away(): void
    {
        $t = $this->a;
        $token = $this->phoneOf($t, $this->rider);
        $this->assertSame(0, DB::table('rider_devices')->where('token_hash', $token)->count());
        $this->api($t, 'get', '/work')->assertOk();
        $device = $this->in($t, fn () => RiderDevice::query()->sole());

        $this->signIn($t, $this->owner($t));
        $this->call_('get', $this->url($t, "/app/riders/{$this->rider->ulid}"))->assertOk()->assertSee('Pixel 8')->assertDontSee($token);
        $this->call_('delete', $this->url($t, "/app/riders/{$this->rider->ulid}/phones/{$device->ulid}"))->assertSessionHas('status');
        $this->api($t, 'get', '/work')->assertUnauthorized()->assertJson(['code' => 'signed_out']);

        // Another password, another address, and deactivation each end every phone.
        foreach (['password' => 'another-horse-8', 'email' => 'new@rider.example'] as $field => $value) {
            $this->token = $this->phoneOf($t, $this->rider);
            $this->in($t, fn () => $this->rider->user->update([$field => $value]));
            $this->api($t, 'get', '/work')->assertUnauthorized();
            $this->in($t, fn () => $this->rider->user->update(['password' => self::PASSWORD]));
        }

        $this->phoneOf($t, $this->rider);
        $this->in($t, fn () => app(RiderManager::class)->setActive($this->rider, false));
        $this->api($t, 'get', '/work')->assertUnauthorized();
        $this->api($t, 'post', '/session', ['email' => 'new@rider.example', 'password' => self::PASSWORD, 'installation' => (string) Str::uuid(), 'name' => 'x', 'platform' => 'ios', 'version' => '1.0.0'])->assertStatus(422);
    }

    public function test_one_phone_belongs_to_the_rider_who_signed_in_last(): void
    {
        $phone = (string) Str::uuid();
        $first = $this->phoneOf($this->a, $this->rider, $phone);
        $this->phoneOf($this->a, $this->rider($this->a, $this->branch, 'Second Rider'), $phone);
        $this->api($this->a, 'get', '/work')->assertOk()->assertJsonPath('rider.name', 'Second Rider');
        $this->token = $first;
        $this->api($this->a, 'get', '/work')->assertUnauthorized();
    }

    public function test_sign_in_shares_its_limit_with_the_web_page_and_refuses_other_accounts(): void
    {
        $t = $this->a;
        $email = $this->in($t, fn () => $this->rider->user->email);
        $body = fn (string $email, string $password) => ['email' => $email, 'password' => $password, 'installation' => (string) Str::uuid(), 'name' => 'x', 'platform' => 'ios', 'version' => '1.0.0'];
        $this->api($t, 'post', '/session', $body($this->owner($t)->email, self::PASSWORD))->assertStatus(422);

        for ($i = 0; $i < 3; $i++) {
            $this->api($t, 'post', '/session', $body($email, 'wrong'))->assertStatus(422);
        }

        $this->flushSession();
        $this->post($this->url($t, '/rider/login'), ['email' => $email, 'password' => 'wrong']);
        $this->post($this->url($t, '/rider/login'), ['email' => $email, 'password' => 'wrong']);
        $this->api($t, 'post', '/session', $body($email, self::PASSWORD))->assertStatus(422)->assertJsonPath('errors.email.0', fn ($m) => str_contains($m, 'Too many'));
    }

    public function test_a_plan_without_the_app_an_old_app_and_a_closed_company(): void
    {
        $t = $this->a;
        $this->phoneOf($t, $this->rider);
        config(['platform.rider_app.min_version' => '1.2.0']);
        $this->api($t, 'get', '/work')->assertStatus(426)->assertJson(['code' => 'update']);
        $this->api($t, 'get', '/work', headers: ['X-App-Version' => '1.10.0'])->assertOk();
        config(['platform.rider_app.min_version' => '1.0.0']);
        $this->context()->runAsPlatform(fn () => TenantFeatureOverride::query()->create(['tenant_id' => $t->id, 'feature_key' => 'mobile_app', 'value' => 0, 'reason' => 'Test']));
        $this->api($t, 'get', '/work')->assertForbidden()->assertJson(['code' => 'plan']);
        $this->assertAll('done', $this->send($t, [$this->act('duty.in')])); // What was done before still arrives.
        $email = $this->in($t, fn () => $this->rider->user->email);
        $this->api($t, 'post', '/session', ['email' => $email, 'password' => self::PASSWORD, 'installation' => (string) Str::uuid(), 'name' => 'x', 'platform' => 'ios', 'version' => '1.0.0'])->assertForbidden()->assertJson(['code' => 'plan']);
        $t->update(['status' => 'suspended']);
        $this->api($t, 'get', '/company')->assertForbidden()->assertJson(['code' => 'company_closed']);
    }

    public function test_a_rider_sees_and_changes_only_their_own_work_in_their_own_company(): void
    {
        $t = $this->a;
        $shipment = $this->codParcel();
        $second = $this->rider($t, $this->branch, 'Second Rider');
        $run = $this->sendOut($t, $second, $shipment);
        $stop = $this->stopOf($t, $shipment);
        $token = $this->phoneOf($t, $this->rider);
        $this->assertSame([], $this->api($t, 'get', '/work')->json('runs'));
        $this->assertSame('refused', $this->send($t, [$this->act('stop.fail', ['stop' => $stop->ulid, 'reason' => 'unavailable'])], true)->json('results.0.status'));
        $this->assertSame('refused', $this->send($t, [$this->act('run.finish', ['run' => $run->ulid])], true)->json('results.0.status'));
        $this->api($t, 'post', "/stops/{$stop->ulid}/code")->assertNotFound();
        $this->assertSame('loaded', $this->in($t, fn () => $stop->fresh()->status));

        // An action of someone else is not answered with their result.
        $this->phoneOf($t, $second);
        $action = $this->act('stop.deliver', ['stop' => $stop->ulid, 'recipient' => 'Rafiq', 'collected' => '1500']);
        $this->assertAll('done', $this->send($t, [$action]));
        $id = $this->api($t, 'get', '/history')->json('items.0.id');
        $this->token = $token;
        $this->assertSame('refused', $this->send($t, [$action])->json('results.0.status'));
        $this->api($t, 'get', "/history/{$id}/photo")->assertNotFound();
        $this->assertSame([], $this->api($t, 'get', '/history')->json('items'));

        $b = $this->tenant('beta');
        $this->api($b, 'get', '/work')->assertUnauthorized();
        $this->api($b, 'get', '/company')->assertOk()->assertJsonPath('name', 'Beta Couriers');
        $this->withHeaders(['Accept' => 'application/json'])->get('http://nobody.courier.test/api/rider/v1/company')->assertNotFound();
    }

    public function test_cash_is_handed_in_once_and_the_picture_follows(): void
    {
        $t = $this->a;
        $shipment = $this->codParcel();
        $this->sendOut($t, $this->rider, $shipment);
        $this->phoneOf($t, $this->rider);
        $this->send($t, [$this->act('stop.deliver', ['stop' => $this->stopOf($t, $shipment)->ulid, 'recipient' => 'Rafiq', 'collected' => '1500'])]);
        $first = $this->api($t, 'get', '/work');
        $this->assertSame('1500.0000', $first->json('cash.held.0.total'));
        $this->api($t, 'get', '/work', headers: ['If-None-Match' => $first->headers->get('ETag')])->assertStatus(304);
        $body = ['currency' => 'PKR', 'collections' => [$first->json('cash.held.0.items.0.id')], 'operation_id' => (string) Str::uuid()];
        $number = $this->api($t, 'post', '/cash', $body)->assertOk()->json('number');
        $this->assertSame($number, $this->api($t, 'post', '/cash', $body)->assertOk()->json('number'));
        $this->api($t, 'post', '/cash', [...$body, 'operation_id' => (string) Str::uuid()])->assertStatus(422);
        $this->assertHolds(['rider_cash' => '0.00', 'awaiting_count' => '1500.00'], $t);
        $this->assertSame([], $this->api($t, 'get', '/work', headers: ['If-None-Match' => $first->headers->get('ETag')])->assertOk()->json('cash.held'));
    }

    public function test_the_answers_are_in_the_language_of_the_app(): void
    {
        $this->phoneOf($this->a, $this->rider);
        $labels = fn (string $locale) => $this->api($this->a, 'get', '/work', headers: ['X-Locale' => $locale])->json('rules.reasons.delivery');
        $this->assertSame('Nobody there', $labels('en')['unavailable']);
        $this->assertNotSame('Nobody there', $labels('ar')['unavailable']);
        $this->assertNotSame($labels('ar')['unavailable'], $labels('ur')['unavailable']);
        $this->assertSame('Nobody there', $labels('xx')['unavailable']);
    }

    public function test_a_change_reaches_the_phone_by_push_without_personal_data(): void
    {
        $t = $this->a;
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        $path = (string) tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($path, json_encode(['project_id' => 'demo-project', 'client_email' => 'push@demo.example', 'private_key' => $pem]));
        Http::preventStrayRequests();
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'access-1']), 'fcm.googleapis.com/*' => Http::sequence()->push(['name' => 'm1'])->push(['error' => ['code' => 404]], 404)]);
        $this->phoneOf($t, $this->rider);
        $this->api($t, 'put', '/session', ['push_token' => 'phone-address'], ['X-Locale' => 'ur'])->assertNoContent();
        $this->assertFalse(app(Fcm::class)->isSetUp());
        $this->assignTo($t, $this->rider, $this->codParcel());
        Http::assertNothingSent();

        config(['services.fcm.credentials' => $path]);
        Cache::flush();
        app()->forgetInstance(Fcm::class);
        $this->assignTo($t, $this->rider, $this->codParcel());
        Http::assertSent(function ($request) use ($key) {
            if (! str_contains($request->url(), 'oauth2')) {
                return false;
            }

            [$head, $claims, $signature] = explode('.', $request['assertion']);

            return openssl_verify("{$head}.{$claims}", (string) base64_decode(strtr($signature, '-_', '+/')), openssl_pkey_get_details($key)['key'], OPENSSL_ALGO_SHA256) === 1;
        });
        Http::assertSent(fn ($request) => $request->url() === 'https://fcm.googleapis.com/v1/projects/demo-project/messages:send' && $request->hasHeader('Authorization', 'Bearer access-1')
            && $request['message']['token'] === 'phone-address' && $request['message']['notification']['title'] === __('Your work has changed', locale: 'ur') && ! str_contains($request->body(), 'Rafiq'));
        // Google says that this phone is gone.
        $this->assignTo($t, $this->rider, $this->codParcel());
        $this->in($t, fn () => $this->assertNull(RiderDevice::query()->sole()->push_token));
        unlink($path);
    }

    public function test_a_failure_of_the_server_is_tried_again_and_then_shown_to_staff(): void
    {
        $t = $this->a;
        $this->phoneOf($t, $this->rider);
        $this->mock(RiderManager::class)->shouldReceive('checkIn')->andThrow(new \RuntimeException('Broken'))->shouldReceive('setBreak');
        $batch = [$this->act('duty.in'), $this->act('break.start')];

        for ($i = 0; $i < 4; $i++) {
            $this->assertSame(['error'], array_column($this->send($t, $batch)->json('results'), 'status'));
        }

        $this->assertSame(['refused', 'done'], array_column($this->send($t, $batch)->json('results'), 'status'));
        $this->in($t, fn () => $this->assertSame(1, RiderAction::query()->where('status', 'refused')->count()));
    }
}
