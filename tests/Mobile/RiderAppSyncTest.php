<?php

namespace Tests\Mobile;

use App\Modules\Dispatch\Dispatcher;
use App\Modules\Dispatch\Models\DeliveryAttempt;
use App\Modules\Dispatch\Models\DeliverySettings;
use App\Modules\Dispatch\Models\ProofOfDelivery;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\CashTransfer;
use App\Modules\RiderApp\ActionInbox;
use App\Modules\RiderApp\Devices;
use App\Modules\RiderApp\Models\RiderAction;
use App\Modules\RiderApp\Models\RiderLocation;
use App\Modules\RiderApp\Models\RiderUpload;
use App\Tenancy\Files\StoredFile;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Support\Finance;
use Tests\TestCase;

/**
 * The app's own code (mobile/rider_app/lib) against this server over HTTP: mobile/rider_app/test/server/day_test.dart
 * plays the phone in three parts, and staff work in between. Needs Flutter; FLUTTER names the program if it is not in the path.
 */
class RiderAppSyncTest extends TestCase
{
    use DatabaseTruncation, Finance;

    private const PORT = 8199;

    private ?Process $server = null;

    private string $phone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->phone = storage_path('framework/testing/phone-'.getmypid());
        File::ensureDirectoryExists($this->phone);
        $this->server = new Process([PHP_BINARY, '-d', 'opcache.jit_buffer_size=0', '-S', '127.0.0.1:'.self::PORT, base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], public_path(), ['PHP_CLI_SERVER_WORKERS' => '4', ...array_filter($_ENV, is_string(...))]);
        $this->server->start();
    }

    protected function tearDown(): void
    {
        $this->server?->stop(2);
        File::deleteDirectory($this->phone);
        parent::tearDown();
    }

    private function phone(string $part, array $data = []): void
    {
        $process = new Process([getenv('FLUTTER') ?: 'flutter', 'test', '--no-pub', '--reporter=expanded', 'test/server/day_test.dart'], base_path('mobile/rider_app'), ['PHONE_PART' => $part, 'PHONE_DIR' => $this->phone, 'PHONE_PORT' => (string) self::PORT, 'PHONE_DATA' => json_encode($data)], null, 90);
        $process->run();
        $this->assertTrue($process->isSuccessful(), "The phone failed in the {$part}:\n".$process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('All tests passed', $process->getOutput());
    }

    public function test_the_app_works_a_day_offline_and_everything_counts_once(): void
    {
        $this->platformReady();
        $t = $this->tenant('alpha');
        $owner = $this->owner($t);
        $branch = $this->branch($t, 'LHE');
        $this->rates($t);
        $rider = $this->rider($t, $branch);
        $merchant = $this->merchant($t, ['billing_type' => 'account'])->ulid;
        $parcel = fn (string $cod, array $more = []) => $this->ready($t, $branch, ['merchant' => $merchant, 'payment_method' => 'account', 'cod_amount' => $cod, ...$more]);
        $this->in($t, fn () => DeliverySettings::current()->update(['needs_signature' => true, 'needs_photo' => true, 'needs_position' => true]));
        [$paid, $pieces, $closed, $gone] = [$parcel('1500'), $parcel('0', ['pieces' => [['weight' => '1'], ['weight' => '1']]]), $parcel('700'), $parcel('300')];
        $pickup = $this->book($t, $branch, ['merchant' => $merchant, 'payment_method' => 'account', 'pickup_date' => now($t->timezone)->toDateString()]);
        $run = $this->assignTo($t, $rider, $paid, $pieces, $closed, $gone, $pickup);
        $numbers = ['paid' => $paid->tracking_no, 'pieces' => $pieces->tracking_no, 'closed' => $closed->tracking_no, 'gone' => $gone->tracking_no, 'pickup' => $pickup->tracking_no];

        $this->phone('morning', ['host' => 'alpha.courier.test', 'email' => $rider->user->email, 'password' => self::PASSWORD, 'numbers' => $numbers, 'run' => $run->ulid]);
        $this->in($t, function () {
            $this->assertSame(0, RiderAction::query()->count());
            $this->assertSame(0, ProofOfDelivery::query()->count());
        });

        // While the phone had no connection, the branch took one parcel off the run.
        $this->in($t, fn () => app(Dispatcher::class)->drop($owner, $this->stopOf($t, $gone), 'Merchant called'));
        $this->phone('evening');

        $this->in($t, function () use ($paid, $pieces, $closed, $pickup, $run, $rider) {
            $this->assertSame(['delivered', 'delivered', 'delivery_attempted', 'picked_up'], collect([$paid, $pieces, $closed, $pickup])->map(fn ($s) => $s->fresh()->status)->all());
            $this->assertSame([2, 4], [ProofOfDelivery::query()->count(), DeliveryAttempt::query()->count()]);
            $this->assertSame('1500.0000', CashCollection::query()->sole()->amount);
            $this->assertSame(6, StoredFile::query()->where('kind', 'proofs')->count(), 'Sent twice, stored once.');
            $this->assertSame(2, RiderUpload::query()->whereNull('used_at')->count(), 'The files of the refused delivery wait for staff.');
            $proof = ProofOfDelivery::query()->where('shipment_id', $paid->id)->sole();
            $this->assertEqualsWithDelta(120, $proof->delivered_at->diffInMinutes(now()), 6, 'The time at the door, not the time of sending.');
            $this->assertEqualsWithDelta(170, $run->fresh()->started_at->diffInMinutes(now()), 6);
            $this->assertSame(['run.load', 'stop.deliver'], RiderAction::query()->where('status', 'refused')->orderBy('id')->pluck('kind')->all());
            $this->assertSame(1, $rider->shifts()->count());
            $this->assertSame(1, CashTransfer::query()->count());
            $this->assertSame(2, RiderLocation::query()->count());
        });
        $this->assertSame('0.00', $this->holds($t, 'rider_cash'));
        $this->assertChain($t, $paid);
        $this->assertChain($t, $pickup);

        $this->in($t, function () use ($owner) {
            RiderAction::query()->with('rider')->where('status', 'refused')->get()->each(fn ($a) => app(ActionInbox::class)->settle($owner, $a, 'Bring it back to the branch.'));
        });
        $this->phone('night');
        $this->in($t, fn () => app(Devices::class)->signOutAll($rider->user));
        $this->phone('signed-out');
    }
}
