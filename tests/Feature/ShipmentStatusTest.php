<?php

namespace Tests\Feature;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\Models\Branch;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentEvent;
use App\Modules\Shipments\Models\ShipmentStatus;
use App\Modules\Shipments\OperationsDefaults;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Operations;
use Tests\TestCase;

class ShipmentStatusTest extends TestCase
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
    }

    private function step(Shipment $s, array $data, ?string $as = null)
    {
        return $this->call_('post', $this->url($this->tenant, "/app/shipments/{$s->ulid}/status"), ['from' => $s->status, 'operation_id' => (string) Str::uuid(), ...$data]);
    }

    /** Every status against every other: exactly the documented steps are possible. */
    public function test_every_pair_of_statuses(): void
    {
        $rules = OperationsDefaults::rules();
        $all = array_column(OperationsDefaults::statuses(), 3, 0);
        $owner = $this->owner($this->tenant);
        $this->assertCount(22, $all);

        foreach ([[$this->karachi, false], [$this->lahore, true]] as [$destination, $local]) {
            $s = $this->book($this->tenant, $this->lahore, ['destination_branch' => $destination->ulid]);

            $this->in($this->tenant, function () use ($s, $rules, $all, $owner, $local, $destination) {
                foreach ($all as $from => $category) {
                    foreach (array_keys($all) as $to) {
                        $allowed = in_array($to, $rules[$from] ?? [], true) || ($local && in_array("{$to}*", $rules[$from] ?? [], true)) || ($from === 'on_hold' && $to === 'sorting');
                        // Handing over needs its proof; the delivery form gives it as the cause.
                        $cause = in_array($all[$to], [StatusCategory::Delivered, StatusCategory::Returned], true) ? ['cause' => 'delivery'] : [];
                        DB::table('shipments')->where('id', $s->id)->update(['status' => $from, 'category' => $category->value, 'held_from_status' => $from === 'on_hold' ? 'sorting' : null, 'closed_at' => $category->isClosed() ? now() : null, 'current_branch_id' => $this->lahore->id]);

                        try {
                            app(StatusMachine::class)->move($s, $to, $owner, ['operation_id' => (string) Str::uuid(), 'branch' => $to === 'received_destination' ? $destination : $this->lahore, 'remarks' => 'r', 'received_by' => 'x', ...$cause]);
                            $moved = true;
                        } catch (DomainRuleViolation) {
                            $moved = false;
                        }

                        $this->assertSame($allowed, $moved, "{$from} -> {$to}, ".($local ? 'one branch' : 'two branches'));
                    }
                }
            });
        }
    }

    public function test_a_shipment_travels_through_the_panel(): void
    {
        Storage::fake('local');
        $s = $this->book($this->tenant, $this->lahore);
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $now = fn () => $this->in($this->tenant, fn () => Shipment::query()->findOrFail($s->id));
        $this->step($now(), ['to' => 'received_origin', 'branch' => $this->karachi->ulid])->assertSessionHas('error');
        $this->step($now(), ['to' => 'received_origin', 'branch' => $this->lahore->ulid])->assertSessionHas('status');
        $this->assertSame($this->lahore->id, $now()->current_branch_id);
        $this->step($now(), ['to' => 'sorting']);
        $this->step($now(), ['to' => 'dispatched_origin']);
        $this->assertNull($now()->current_branch_id);
        $this->step($now(), ['to' => 'received_destination', 'branch' => $this->lahore->ulid])->assertSessionHas('error');
        $this->step($now(), ['to' => 'received_destination', 'branch' => $this->karachi->ulid])->assertSessionHas('status');
        $this->step($now(), ['to' => 'out_for_delivery']);
        $this->step($now(), ['to' => 'delivery_attempted'])->assertSessionHas('error'); // needs a remark
        $this->step($now(), ['to' => 'delivered', 'received_by' => 'Rafiq'])->assertSessionHas('error'); // needs the delivery form
        $form = $this->url($this->tenant, "/app/shipments/{$s->ulid}/hand-over");
        $this->call_('get', $form)->assertOk()->assertSee('Record a delivery');
        $this->call_('post', $form, ['from' => $now()->status, 'operation_id' => (string) Str::uuid()])->assertSessionHasErrors('recipient');
        $this->call_('post', $form, ['from' => $now()->status, 'operation_id' => (string) Str::uuid(), 'recipient' => 'Rafiq', 'photo' => UploadedFile::fake()->image('proof.jpg')])->assertSessionHas('status');
        $done = $now();
        $this->assertNotNull($done->delivered_at);
        $this->assertNotNull($done->closed_at);
        $proof = $this->in($this->tenant, fn () => $done->proofs()->firstOrFail());
        $this->assertNotNull($proof->photo_file_id);
        $this->call_('get', $this->url($this->tenant, "/app/shipments/{$s->ulid}"))->assertOk()->assertSee('Rafiq')->assertSee('Proof of delivery')->assertSee("/proofs/{$proof->ulid}/photo", false);
    }

    public function test_a_repeated_or_outdated_request_changes_nothing(): void
    {
        $s = $this->book($this->tenant, $this->lahore);
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $data = ['to' => 'received_origin', 'branch' => $this->lahore->ulid, 'operation_id' => (string) Str::uuid()];
        $this->step($s, $data)->assertSessionHas('status');
        $this->step($s, $data)->assertSessionHas('status');
        $this->assertSame(2, $this->in($this->tenant, fn () => ShipmentEvent::query()->count()));
        // The page still showed "booked" when someone pressed Cancel.
        $this->step($s, ['to' => 'cancelled', 'remarks' => 'x'])->assertSessionHas('error');
        $this->step($this->book($this->tenant, $this->lahore), $data)->assertSessionHas('error'); // an id belongs to one shipment
    }

    public function test_hold_returns_to_where_it_was(): void
    {
        $s = $this->book($this->tenant, $this->lahore);
        $this->move($this->tenant, $s, 'received_origin', $this->lahore);
        $this->move($this->tenant, $s, 'sorting', $this->lahore);
        $this->move($this->tenant, $s, 'on_hold');
        $this->assertSame('sorting', $s->held_from_status);
        $this->move($this->tenant, $s, 'sorting', $this->lahore);
        $this->assertNull($s->held_from_status);
    }

    public function test_closed_shipments_reopen_only_with_permission_and_reason(): void
    {
        $s = $this->deliver($this->tenant, $this->book($this->tenant, $this->lahore), $this->lahore, $this->karachi);
        $url = $this->url($this->tenant, "/app/shipments/{$s->ulid}/correct");
        $this->signIn($this->tenant, $this->staff($this->tenant, 'operations_manager', 'Omar'));
        $may = $this->in($this->tenant, fn () => $this->app['auth']->user()?->hasPermission('shipments.correct'));
        $this->call_('post', $url, ['reason' => 'Wrong parcel', 'operation_id' => (string) Str::uuid()])->assertStatus($may ? 302 : 403);
        $this->signIn($this->tenant, $this->owner($this->tenant));

        if (! $may) {
            $this->call_('post', $url, ['operation_id' => (string) Str::uuid()])->assertSessionHasErrors('reason');
            $this->call_('post', $url, ['reason' => 'Wrong parcel', 'operation_id' => (string) Str::uuid()])->assertSessionHas('status');
        }

        $now = $this->in($this->tenant, fn () => Shipment::query()->findOrFail($s->id));
        $this->assertSame(['out_for_delivery', null, null], [$now->status, $now->closed_at, $now->delivered_at]);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $this->tenant->id, 'action' => 'shipment.corrected']);
    }

    public function test_many_numbers_are_updated_and_each_result_is_shown(): void
    {
        $a = $this->book($this->tenant, $this->lahore);
        $b = $this->book($this->tenant, $this->lahore, ['pieces' => [['weight' => '1'], ['weight' => '1']]]);
        $done = $this->deliver($this->tenant, $this->book($this->tenant, $this->lahore), $this->lahore, $this->karachi);
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $url = $this->url($this->tenant, '/app/shipments/update-many');
        $response = $this->call_('post', $url, ['numbers' => strtolower($a->tracking_no)."\n{$b->tracking_no}-01, {$b->tracking_no}-02\n{$done->tracking_no} NOPE1", 'to' => 'received_origin', 'branch' => $this->lahore->ulid, 'operation_id' => (string) Str::uuid()]);
        $results = $response->baseResponse->getSession()->get('results');
        $this->assertSame([true, true, true, false, false], array_column($results, 1));
        $this->assertSame(['received_origin', 'received_origin', 'delivered'], $this->in($this->tenant, fn () => Shipment::query()->orderBy('id')->pluck('status')->all()));
        $this->call_('get', $url)->assertOk()->assertSee('3 of 5 updated');
    }

    public function test_the_company_shapes_its_own_workflow(): void
    {
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $url = $this->url($this->tenant, '/app/operations/statuses');
        $form = ['label' => 'At customs', 'public_label' => 'Customs check', 'permission' => 'shipments.handle', 'category' => 'transit', 'is_public' => '1', 'next' => ['received_hub' => 'yes', 'received_destination' => 'yes'], 'before' => ['in_transit']];
        $this->call_('post', $url, $form)->assertSessionHasNoErrors()->assertRedirect($url);
        $status = $this->in($this->tenant, fn () => ShipmentStatus::query()->where('label', 'At customs')->firstOrFail());
        $s = $this->book($this->tenant, $this->lahore);

        foreach ([['received_origin', $this->lahore], ['sorting', $this->lahore], ['dispatched_origin', null], ['in_transit', null], [$status->code, null], ['received_destination', $this->karachi]] as [$to, $branch]) {
            $this->move($this->tenant, $s, $to, $branch);
        }

        $this->call_('delete', "{$url}/{$status->ulid}")->assertSessionHas('error'); // used
        $booked = $this->in($this->tenant, fn () => ShipmentStatus::query()->where('code', 'booked')->firstOrFail());
        $this->call_('delete', "{$url}/{$booked->ulid}")->assertSessionHas('error'); // built in
        $this->call_('put', "{$url}/{$booked->ulid}", ['label' => 'New', 'public_label' => 'Booked', 'permission' => 'shipments.handle', 'is_public' => '1', 'next' => ['cancelled' => 'yes', 'nonsense' => 'yes']])->assertSessionHas('status');
        $fresh = $this->book($this->tenant, $this->lahore);
        app()->forgetScopedInstances();
        $this->expectException(DomainRuleViolation::class);
        $this->move($this->tenant, $fresh, 'received_origin', $this->lahore);
    }
}
