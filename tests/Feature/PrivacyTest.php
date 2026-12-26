<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\RunWork;
use App\Modules\Identity\Models\User;
use App\Modules\Privacy\Purge;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Tickets;
use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Finance;
use Tests\TestCase;

class PrivacyTest extends TestCase
{
    use Finance, RefreshDatabase;

    private Tenant $t;

    private Branch $branch;

    private Rider $rider;

    private const ZOYA = ['name' => 'Zoya Qutbuddin', 'phone' => '0301 7654321', 'email' => 'zoya.q@post.example', 'line1' => '77 Hibiscus Lane', 'city' => 'Lahore'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        Mail::fake();
        Storage::fake('local');
        $this->t = $this->tenant();
        $this->branch = $this->branch($this->t, 'LHE');
        $this->rates($this->t);
        $this->rider = $this->rider($this->t, $this->branch);
    }

    /** Delivered to Zoya with a signature, and counted. */
    private function parcel(array $change = []): Shipment
    {
        $change = ['receiver' => self::ZOYA, ...$change];
        $name = $change['receiver']['name'];
        $s = $this->ready($this->t, $this->branch, ['instructions' => "Ring for {$name}", ...$change]);
        $this->sendOut($this->t, $this->rider, $s);
        $this->in($this->t, function () use ($s, $name) {
            app(RunWork::class)->deliver($this->rider->user, $this->stopOf($this->t, $s), ['operation_id' => $this->id(), 'recipient' => $name, 'note' => "{$name} was kind"]);
            $file = app(TenantStorage::class)->store(UploadedFile::fake()->image('s.png'), 'proofs');
            DB::table('proofs_of_delivery')->where('shipment_id', $s->id)->update(['signature_file_id' => $file->id, 'latitude' => 31.5, 'longitude' => 74.3]);
        });

        return $s->refresh();
    }

    /** @return list<string> every table and column in which the words are found */
    private function traces(string $words, ?int $tenant = null): array
    {
        $found = [];

        foreach (Schema::getTables(DB::getDatabaseName()) as ['name' => $table]) {
            foreach (Schema::getColumns($table) as $column) {
                if (in_array($column['type_name'], ['varchar', 'text', 'mediumtext', 'longtext', 'json'], true)
                    && DB::table($table)->when($tenant && Schema::hasColumn($table, 'tenant_id'), fn ($q) => $q->where('tenant_id', $tenant))->whereRaw("lower(cast(`{$column['name']}` as char)) like ?", ['%'.mb_strtolower($words).'%'])->exists()) {
                    $found[] = "{$table}.{$column['name']}";
                }
            }
        }

        return $found;
    }

    private function page(string $path): string
    {
        return $this->url($this->t, "/app/privacy{$path}");
    }

    private function money(): array
    {
        return array_map(fn ($t) => DB::table($t)->where('tenant_id', $this->t->id)->orderBy('id')->get()->toJson(), ['journal_entries', 'journal_lines', 'cash_collections', 'shipment_charges']);
    }

    public function test_a_person_is_erased_everywhere_and_no_amount_changes(): void
    {
        $s = $this->parcel();
        $open = $this->book($this->t, $this->branch, ['receiver' => self::ZOYA]);
        $other = $this->parcel(['receiver' => ['name' => 'Kamran Other', 'phone' => '+92 300 9998887', 'email' => null]]);
        $ticket = $this->in($this->t, fn () => app(Tickets::class)->open(['topic' => 'question', 'subject' => 'Zoya asks', 'body' => 'I am Zoya', 'source' => 'website', 'name' => self::ZOYA['name'], 'email' => self::ZOYA['email'], 'phone' => null, 'locale' => 'en', 'files' => []], null));
        $this->signIn($this->t, $this->owner($this->t));

        // Another way to write the same number finds the same person.
        $query = '/person?'.http_build_query(['phone' => '+92 301 765 4321', 'email' => self::ZOYA['email']]);
        $this->call_('get', $this->page($query))->assertOk()->assertSee('1 shipment is still open')->assertSee('1 ticket is not closed');
        $who = ['phone' => '+92 301 765 4321', 'email' => self::ZOYA['email'], 'checked' => 1];
        $this->call_('post', $this->page('/person/erase'), $who);
        $this->assertNotSame([], $this->traces('zoya'), 'Open shipments stop it.');

        $this->move($this->t, $open, 'cancelled');
        $this->in($this->t, fn () => Ticket::query()->whereKey($ticket->id)->update(['state' => 'closed', 'closed_at' => now()]));
        $this->call_('post', $this->page('/person/erase'), ['checked' => null] + $who)->assertSessionHasErrors('checked');

        $export = $this->call_('post', $this->page('/person/export'), $who)->assertOk()->streamedContent();
        $data = json_decode($export, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([2, 1, 1], [count($data['shipments_received']), count($data['tickets']), count($data['deliveries'])]);
        $this->assertStringNotContainsString('Sana Sender', (string) json_encode([...$data, 'messages' => []]), 'Others on the same parcel are not handed out.');
        $this->assertStringNotContainsString('Kamran', $export);

        $before = [$this->money(), $this->in($this->t, fn () => Shipment::query()->orderBy('id')->get(['total_amount', 'status', 'delivered_at', 'receiver_city'])->toJson())];
        $this->call_('post', $this->page('/person/erase'), $who)->assertSessionHasNoErrors()->assertSessionHas('status');

        foreach (['zoya', '7654321', 'hibiscus'] as $words) {
            $this->assertSame([], $this->traces($words), $words);
        }

        $this->assertSame($before, [$this->money(), $this->in($this->t, fn () => Shipment::query()->orderBy('id')->get(['total_amount', 'status', 'delivered_at', 'receiver_city'])->toJson())]);
        $this->assertBooksRight($this->t);
        $this->assertSame('Kamran Other', $other->fresh()->receiver_name);
        $this->assertSame('Sana Sender', $s->fresh()->sender_name);
        $this->in($this->t, fn () => $this->assertCount(1, Storage::disk(config('tenancy.disk'))->allFiles("tenants/{$this->t->ulid}/proofs")));
        $this->call_('get', $this->url($this->t, "/app/shipments/{$s->ulid}"))->assertOk()->assertSee('[erased]');
    }

    public function test_a_customer_takes_the_data_along_and_closes_the_account(): void
    {
        $customer = $this->customer($this->t, 'Omid Sattar');
        // A number typed into a profile proves nothing: the parcels of its real owner stay out of it.
        $this->in($this->t, fn () => $customer->update(['phone' => self::ZOYA['phone']]));
        $this->parcel();
        $own = $this->parcel(['sender' => ['name' => 'Omid Sattar', 'phone' => '+92 302 1010101'], 'receiver' => ['name' => 'His Mother', 'phone' => '+92 302 2020202']]);
        DB::table('shipments')->where('id', $own->id)->update(['customer_id' => $customer->id]);
        $this->signIn($this->t, $customer);
        $url = fn (string $path = '') => $this->url($this->t, "/account/data{$path}");
        $this->call_('get', $url())->assertOk();
        $this->call_('post', $url('/export'), ['current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $export = $this->call_('post', $url('/export'), ['current_password' => self::PASSWORD])->assertOk()->streamedContent();
        $this->assertStringContainsString($own->tracking_no, $export);
        $this->assertStringNotContainsString('Zoya', $export);
        $this->assertStringNotContainsString('Mother', $export);

        $this->call_('post', $url('/erase'), ['current_password' => self::PASSWORD])->assertRedirect($this->url($this->t, '/account/login'));
        $this->assertSame([], $this->traces('omid'));
        $this->assertSame([], $this->traces('1010101'));
        $this->assertNotSame([], $this->traces('zoya'));
        $this->call_('post', $this->url($this->t, '/account/login'), ['email' => $customer->email, 'password' => self::PASSWORD])->assertSessionHasErrors();
        $this->assertBooksRight($this->t);
    }

    public function test_each_company_decides_how_long_it_keeps_what_and_money_stays(): void
    {
        $s = $this->parcel();
        $due = $this->delivered($this->t, $this->branch, $this->rider, ['cod_amount' => '900', 'receiver' => self::ZOYA]);
        $other = $this->tenant('beta');
        $b = $this->branch($other, 'KHI', 'Karachi');
        $this->rates($other);
        $theirs = $this->book($other, $b, ['receiver' => self::ZOYA]);
        $this->move($other, $theirs, 'cancelled');
        $this->signIn($this->t, $this->owner($this->t));
        $this->call_('get', $this->page(''))->assertOk();
        $days = ['logs' => 30, 'messages' => 90, 'positions' => 30, 'proofs' => 100, 'tickets' => 400, 'shipments' => 200, 'audit' => 2000];
        $this->call_('put', $this->page('/retention'), ['days' => ['shipments' => 3] + $days])->assertSessionHasErrors('days.shipments');
        $this->call_('put', $this->page('/retention'), ['days' => $days])->assertSessionHasNoErrors();

        $this->travel(101)->days();
        $this->artisan('data:prune')->assertSuccessful();
        $this->assertSame(0, DB::table('proofs_of_delivery')->whereNotNull('signature_file_id')->count());
        $this->assertSame(['Zoya Qutbuddin', 0], [$s->fresh()->receiver_name, DB::table('messages')->count()]);

        $money = $this->money();
        $this->travel(100)->days();
        $this->artisan('data:prune')->assertSuccessful();
        $this->assertSame('[erased]', $s->fresh()->receiver_name);
        $this->assertSame('[erased]', $s->fresh()->sender_name);
        $this->assertSame('Zoya Qutbuddin', $due->fresh()->receiver_name, 'The rider still has the cash of this one.');
        $this->assertSame('Zoya Qutbuddin', $theirs->fresh()->receiver_name, 'The other company keeps it longer.');
        $this->assertSame($money, $this->money());
        $this->assertBooksRight($this->t);
    }

    public function test_a_closed_company_is_deleted_after_its_time_and_only_the_platforms_own_books_stay(): void
    {
        $this->parcel();
        $other = $this->tenant('beta');
        $this->branch($other, 'KHI', 'Karachi');
        $count = fn (int $id) => collect(Schema::getTables(DB::getDatabaseName()))->pluck('name')->filter(fn ($n) => Schema::hasColumn($n, 'tenant_id'))->mapWithKeys(fn ($n) => [$n => DB::table($n)->where('tenant_id', $id)->count()])->filter()->all();
        $theirs = $count($other->id);
        $this->context()->runAsPlatform(fn () => DB::table('tenants')->where('id', $this->t->id)->update(['status' => TenantStatus::Terminated->value, 'terminated_at' => now()]));
        $admin = $this->admin();
        $this->signInAdmin($admin);
        $url = $this->adminUrl("/companies/{$this->t->ulid}/data");
        $this->call_('delete', $url, ['confirm' => $this->t->slug]);
        $this->assertGreaterThan(0, DB::table('shipments')->where('tenant_id', $this->t->id)->count(), 'Too early.');

        $this->travel(91)->days();
        $this->signInAdmin($admin);
        $this->call_('get', $this->adminUrl("/companies/{$this->t->ulid}"))->assertOk()->assertSee('Delete all data');
        $this->call_('delete', $url, ['confirm' => 'something'])->assertSessionHasErrors('confirm');
        $billed = DB::table('platform_invoices')->where('tenant_id', $this->t->id)->count();
        $this->call_('delete', $url, ['confirm' => $this->t->slug])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([], array_diff(array_keys($count($this->t->id)), [...Purge::KEEP, 'audit_logs']));
        $this->assertSame(1, DB::table('audit_logs')->where('tenant_id', $this->t->id)->count(), 'That it was deleted, and nothing before.');
        $this->assertSame($billed, DB::table('platform_invoices')->where('tenant_id', $this->t->id)->count());
        $this->assertSame([], Storage::disk(config('tenancy.disk'))->allFiles("tenants/{$this->t->ulid}"));
        $this->assertSame([], $this->traces('zoya'));
        $this->assertSame($theirs, $count($other->id));
        $this->assertNothingHangs();
        $this->call_('get', $this->adminUrl("/companies/{$this->t->ulid}"))->assertOk()->assertSee('was deleted on');
        $this->call_('get', $this->adminUrl('/companies'))->assertOk();
        $this->call_('get', $this->adminUrl('/money'))->assertOk();
        $this->call_('get', $this->url($this->t, '/'))->assertNotFound();
    }

    /** No row points at one that is gone. The keys were not checked during the deletion. */
    private function assertNothingHangs(): void
    {
        foreach (Schema::getTables(DB::getDatabaseName()) as ['name' => $table]) {
            foreach (Schema::getForeignKeys($table) as $key) {
                $query = DB::table("{$table} as a")->whereNotExists(function ($q) use ($key) {
                    $q->select(DB::raw(1))->from("{$key['foreign_table']} as b");
                    foreach ($key['columns'] as $i => $column) {
                        $q->whereColumn("b.{$key['foreign_columns'][$i]}", "a.{$column}");
                    }
                });
                foreach ($key['columns'] as $column) {
                    $query->whereNotNull("a.{$column}");
                }
                $this->assertFalse($query->exists(), "{$table}.{$key['name']}");
            }
        }
    }

    public function test_only_people_with_the_right_reach_it(): void
    {
        $clerk = $this->staff($this->t, 'finance_manager');
        $this->signIn($this->t, $clerk);
        $this->call_('get', $this->page(''))->assertForbidden();
        $this->call_('post', $this->page('/person/export'), ['email' => 'a@example.com'])->assertForbidden();
        $owner = $this->owner($this->t);
        $this->signIn($this->t, $owner);
        $this->call_('put', $this->page('/security'), ['require_two_factor' => 1]);
        $this->assertFalse($this->t->fresh()->require_two_factor, 'First the own account, so nobody locks everybody out.');
        $this->in($this->t, fn () => User::query()->whereKey($owner->id)->update(['two_factor_at' => now(), 'two_factor_secret' => encrypt('x', false)]));
        $this->call_('put', $this->page('/security'), ['require_two_factor' => 1]);
        $this->assertTrue($this->t->fresh()->require_two_factor);
    }
}
