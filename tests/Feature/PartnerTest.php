<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Partners\Models\CommissionEntry;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerStatement;
use App\Modules\Partners\Partners;
use App\Modules\Partners\PartnerStatements;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\FranchisePerformance;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Finance;
use Tests\TestCase;

/** Franchises: their agreements, what they earn, and how it is paid. */
class PartnerTest extends TestCase
{
    use Finance, RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private Rider $rider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant(plan: 'Business');
        $this->branch = $this->branch($this->tenant, 'LHE');
        $this->rates($this->tenant);
        $this->rider = $this->rider($this->tenant, $this->branch);
        // Freight 350, fuel 26.25, no COD: charges without tax 376.25.
    }

    /** @param  list<array<string, mixed>>  $rules */
    private function franchise(array $rules, ?Branch $branch = null, ?int $owner = null, string $from = '2020-01-01', ?string $to = null, string $code = 'FR1'): Partner
    {
        return $this->in($this->tenant, function () use ($rules, $branch, $owner, $from, $to, $code) {
            $partner = app(Partners::class)->save(new Partner(['kind' => 'franchise']), ['code' => $code, 'name' => "Franchise {$code}", 'owner_id' => $owner, 'is_active' => true], [($branch ?? $this->branch)->ulid]);
            app(Partners::class)->agree($this->owner($this->tenant), $partner, ['number' => "A-{$code}", 'starts_on' => $from, 'ends_on' => $to, 'note' => null], array_map(fn ($r) => ['service_type_id' => null, ...$r], $rules), null);

            return $partner;
        });
    }

    /** @return list<array{string, string}> */
    private function earned(): array
    {
        return $this->in($this->tenant, fn () => CommissionEntry::query()->orderBy('id')->get()->map(fn ($e) => [$e->event, $e->amount])->all());
    }

    public function test_a_shipment_earns_booking_delivery_and_a_share_of_revenue_once_each(): void
    {
        $f = $this->franchise([['event' => 'booking', 'type' => 'percent', 'value' => '10'], ['event' => 'delivery', 'type' => 'fixed', 'value' => '45'], ['event' => 'revenue', 'type' => 'percent', 'value' => '20']]);
        $shipment = $this->delivered($this->tenant, $this->branch, $this->rider);
        $this->assertSame([['booking', '35.0000'], ['delivery', '45.0000'], ['revenue', '75.2500']], $this->earned());
        $this->assertHolds(['partner_commission' => '155.25'], $this->tenant);
        $this->assertBooksRight($this->tenant);

        // The page of the franchise, its report and the ledger say the same.
        $report = $this->in($this->tenant, fn () => (new FranchisePerformance)->rows(ReportFilters::make($this->owner($this->tenant), [])));
        $this->assertSame([1, 1, 'PKR 376.25', 'PKR 155.25'], [$report[0]['booked'], $report[0]['delivered'], $report[0]['revenue'], $report[0]['commission']]);
        $this->signIn($this->tenant, $this->owner($this->tenant))->get($this->url($this->tenant, "/app/partners/{$f->ulid}"))->assertOk()->assertSee('We owe')->assertDontSee('PKR -')->assertSee('PKR 155.25')->assertSee('PKR 376.25')->assertSee($shipment->tracking_no);
        $this->get($this->url($this->tenant, '/app/reports/franchises'))->assertOk()->assertSee('PKR 155.25');
    }

    public function test_a_corrected_delivery_takes_the_commission_back_and_earns_it_again(): void
    {
        $this->franchise([['event' => 'booking', 'type' => 'fixed', 'value' => '10'], ['event' => 'delivery', 'type' => 'fixed', 'value' => '45'], ['event' => 'revenue', 'type' => 'percent', 'value' => '20']]);
        $shipment = $this->delivered($this->tenant, $this->branch, $this->rider);
        $this->in($this->tenant, fn () => app(StatusMachine::class)->correct($shipment, $this->owner($this->tenant), 'Wrong parcel', $this->id()));
        $this->assertHolds(['partner_commission' => '10.00'], $this->tenant, 'corrected');
        $this->assertBooksRight($this->tenant, 'corrected');
        $this->move($this->tenant, $shipment->refresh(), 'delivered', $this->branch);
        $this->assertHolds(['partner_commission' => '130.25'], $this->tenant, 'delivered again');
        $this->assertBooksRight($this->tenant, 'delivered again');
    }

    public function test_the_rule_for_the_service_and_the_day_decides(): void
    {
        $service = $this->in($this->tenant, fn () => ServiceType::query()->where('code', 'STD')->value('id'));
        $f = $this->franchise([['event' => 'booking', 'type' => 'fixed', 'value' => '10'], ['event' => 'booking', 'service_type_id' => $service, 'type' => 'fixed', 'value' => '25']]);
        $this->ready($this->tenant, $this->branch);
        $this->assertSame([['booking', '25.0000']], $this->earned());

        // Ended today: tomorrow earns nothing, and a new agreement does not reach back to a parcel accepted before it.
        $today = now()->toDateString();
        $agreement = $this->in($this->tenant, fn () => $f->agreements()->first());
        $this->in($this->tenant, fn () => app(Partners::class)->end($agreement, $today));
        $this->travel(2)->days();
        $under = $this->ready($this->tenant, $this->branch);
        $this->assertCount(1, $this->earned());
        $this->in($this->tenant, fn () => app(Partners::class)->agree($this->owner($this->tenant), $f, ['number' => 'A-2', 'starts_on' => now()->toDateString(), 'ends_on' => null, 'note' => null], [['event' => 'booking', 'service_type_id' => null, 'type' => 'fixed', 'value' => '99']], null));
        $this->sendOut($this->tenant, $this->rider, $under);
        $this->handOver($this->tenant, $under);
        $this->assertCount(1, $this->earned());
        $this->ready($this->tenant, $this->branch);
        $this->assertSame(['booking', '99.0000'], $this->earned()[1]);

        $this->refused('in force on some of these days', $this->tenant, fn () => app(Partners::class)->agree($this->owner($this->tenant), $f, ['number' => 'A-3', 'starts_on' => now()->addYear()->toDateString(), 'ends_on' => null, 'note' => null], [], null));
        $this->refused('End it instead', $this->tenant, fn () => app(Partners::class)->remove($f->agreements()->where('number', 'A-2')->firstOrFail()));
    }

    public function test_each_end_of_a_route_earns_for_its_own_franchise(): void
    {
        $khi = $this->branch($this->tenant, 'KHI', 'Karachi');
        $a = $this->franchise([['event' => 'booking', 'type' => 'fixed', 'value' => '10'], ['event' => 'revenue', 'type' => 'percent', 'value' => '10']]);
        $b = $this->franchise([['event' => 'delivery', 'type' => 'fixed', 'value' => '30']], $khi, code: 'FR2');
        $shipment = $this->book($this->tenant, $this->branch, ['destination_branch' => $khi->ulid]);
        $this->deliver($this->tenant, $shipment, $this->branch, $khi);
        $of = fn (Partner $p) => $this->in($this->tenant, fn () => CommissionEntry::query()->where('partner_id', $p->id)->pluck('amount', 'event')->all());
        $this->assertSame(['booking' => '10.0000', 'revenue' => '37.6300'], $of($a));
        $this->assertSame(['delivery' => '30.0000'], $of($b));

        $other = $this->ready($this->tenant, $this->branch);
        $this->move($this->tenant, $other, 'on_hold', $this->branch);
        $this->move($this->tenant, $other->refresh(), 'cancelled', $this->branch);
        $this->assertSame('0.0000', $this->in($this->tenant, fn () => CommissionEntry::query()->where('shipment_id', $other->id)->sum('amount')));
        $this->assertBooksRight($this->tenant);
    }

    public function test_a_statement_is_prepared_approved_by_someone_else_and_paid_once(): void
    {
        $t = $this->tenant;
        $f = $this->franchise([['event' => 'delivery', 'type' => 'fixed', 'value' => '45']]);
        $this->delivered($t, $this->branch, $this->rider, ['payment_method' => 'sender_cash']);
        $this->delivered($t, $this->branch, $this->rider);
        $accountant = $this->staff($t, 'accountant', 'Farah Accountant')->refresh();
        $manager = $this->staff($t, 'finance_manager', 'Imran Manager')->refresh();
        $page = fn (string $path = '') => $this->url($t, "/app/partners/{$f->ulid}{$path}");
        $today = now()->toDateString();

        $this->signIn($t, $accountant)->post($page('/statements'), ['currency' => 'PKR', 'through' => $today, 'amount' => '-10', 'operation_id' => $id = $this->id()])->assertSessionHasErrors('note');
        $this->post($page('/statements'), ['currency' => 'PKR', 'through' => $today, 'amount' => '-10', 'note' => 'Printed forms', 'operation_id' => $id])->assertRedirect();
        $this->post($page('/statements'), ['currency' => 'PKR', 'through' => $today, 'amount' => '-10', 'note' => 'Printed forms', 'operation_id' => $id])->assertRedirect();
        $s = $this->in($t, fn () => PartnerStatement::query()->sole());
        $this->assertSame(['90.0000', '-10.0000', '80.0000'], [$s->commissions, $s->adjustment, $s->net]);
        $this->post($page("/statements/{$s->ulid}/approve"))->assertForbidden();
        $this->get($page("/statements/{$s->ulid}"))->assertOk()->assertSee('someone else must approve it');
        $this->get($page("/statements/{$s->ulid}/pdf"))->assertNotFound();
        $this->refused('someone else must approve', $t, fn () => app(PartnerStatements::class)->approve($accountant, $s));
        $this->refused('not in a statement', $t, fn () => app(PartnerStatements::class)->prepare($accountant, $f, 'PKR', $today, ['amount' => null, 'note' => null], $this->id()));

        $this->signIn($t, $manager)->post($page("/statements/{$s->ulid}/approve"))->assertRedirect();
        $this->assertHolds(['partner_commission' => '80.00'], $t);
        $this->assertBooksRight($t, 'approved');
        $this->get($page("/statements/{$s->ulid}/pdf"))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->post($page("/statements/{$s->ulid}/pay"), ['from' => "branch:{$this->branch->ulid}"])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('paid', $this->in($t, fn () => $s->fresh()->status));
        $this->assertBooksRight($t, 'paid');
        $this->refused('changed this statement', $t, fn () => app(PartnerStatements::class)->pay($manager, $s, $this->branch, null));
        $this->refused('changed this statement', $t, fn () => app(PartnerStatements::class)->discard($s));
        $this->get($page())->assertOk()->assertSee('Settled');
    }

    public function test_discarding_frees_the_commissions_and_reverses_the_adjustment(): void
    {
        $t = $this->tenant;
        $f = $this->franchise([['event' => 'delivery', 'type' => 'fixed', 'value' => '45']]);
        $this->delivered($t, $this->branch, $this->rider);
        $s = $this->in($t, fn () => app(PartnerStatements::class)->prepare($this->owner($t), $f, 'PKR', now()->toDateString(), ['amount' => '5', 'note' => 'Bonus'], $this->id()));
        $manager = $this->staff($t, 'finance_manager');
        $this->in($t, fn () => app(PartnerStatements::class)->approve($manager, $s));
        $this->in($t, fn () => app(PartnerStatements::class)->discard($s));
        $this->assertHolds(['partner_commission' => '45.00'], $t);
        $this->assertBooksRight($t);
        $this->assertSame(0, $this->in($t, fn () => CommissionEntry::query()->whereNotNull('statement_id')->count()));
        $this->refused('nothing to pay', $t, fn () => app(PartnerStatements::class)->prepare($this->owner($t), $f, 'PKR', now()->toDateString(), ['amount' => '-45', 'note' => 'All kept'], $this->id()));
        $this->assertSame(3, $this->in($t, fn () => JournalEntry::query()->whereIn('source_type', ['partner_statement', 'commission'])->orWhere('purpose', 'reversal')->count()));
    }

    public function test_the_owner_sees_the_own_franchise_only_and_changes_nothing(): void
    {
        $t = $this->tenant;
        $khi = $this->branch($t, 'KHI', 'Karachi');
        $user = $this->staff($t, 'franchise_owner', 'Hina Franchise')->refresh();
        $mine = $this->franchise([['event' => 'booking', 'type' => 'fixed', 'value' => '10']], owner: $user->id);
        $theirs = $this->franchise([['event' => 'booking', 'type' => 'fixed', 'value' => '10']], $khi, code: 'FR2');
        $this->ready($t, $khi);

        $this->signIn($t, $user)->get($this->url($t, '/app/partners'))->assertRedirect($this->url($t, "/app/partners/{$mine->ulid}"));
        $this->get($this->url($t, "/app/partners/{$mine->ulid}"))->assertOk()->assertDontSee('Prepare a statement')->assertDontSee('Set the last day');
        $this->get($this->url($t, "/app/partners/{$theirs->ulid}"))->assertNotFound();
        $this->get($this->url($t, '/app/reports/franchises'))->assertOk()->assertSee('Franchise FR1')->assertDontSee('Franchise FR2');
        $this->get($this->url($t, '/app/branches'))->assertOk()->assertSee('LHE')->assertDontSee('KHI');
        $this->put($this->url($t, "/app/partners/{$mine->ulid}"), [])->assertForbidden();
        $this->post($this->url($t, "/app/partners/{$mine->ulid}/agreements"), [])->assertForbidden();
        $this->post($this->url($t, "/app/partners/{$mine->ulid}/statements"), [])->assertForbidden();

        // Taking the branch away takes the access away.
        $this->in($t, fn () => app(Partners::class)->save($mine, ['name' => 'Franchise FR1'], []));
        app()->forgetScopedInstances();
        $this->get($this->url($t, '/app/branches'))->assertOk()->assertDontSee('LHE');
    }

    public function test_the_forms_save_and_refuse(): void
    {
        Storage::fake();
        $t = $this->tenant;
        $this->signIn($t, $this->owner($t))->get($this->url($t, '/app/partners'))->assertOk()->assertSee('No partners yet');
        $this->get($this->url($t, '/app/partners/new'))->assertOk();
        $input = ['kind' => 'franchise', 'code' => 'gul', 'name' => 'Gulberg Franchise', 'is_active' => 1, 'branches' => [$this->branch->ulid]];
        $this->post($this->url($t, '/app/partners'), $input)->assertRedirect()->assertSessionHasNoErrors();
        $p = $this->in($t, fn () => Partner::query()->sole());
        $this->assertSame(['GUL', $this->branch->id], [$p->code, $this->in($t, fn () => $p->branches()->sole()->id)]);
        $this->post($this->url($t, '/app/partners'), $input)->assertSessionHasErrors('code');
        $this->post($this->url($t, '/app/partners'), ['code' => 'TWO', 'branches' => [$this->branch->ulid]] + $input)->assertSessionHas('error');
        $this->assertSame(1, $this->in($t, fn () => Partner::query()->count()));

        $url = $this->url($t, "/app/partners/{$p->ulid}/agreements");
        $rule = ['event' => 'booking', 'service' => null, 'type' => 'percent', 'value' => '12.5'];
        $agreement = ['number' => 'GF-1', 'starts_on' => '2026-01-01', 'file' => UploadedFile::fake()->create('signed.pdf', 20, 'application/pdf')];
        $this->get("{$url}/new")->assertOk();
        $this->post($url, [...$agreement, 'rules' => [$rule, $rule]])->assertSessionHasErrors('rules.1.value');
        $this->post($url, [...$agreement, 'rules' => [['value' => '101'] + $rule]])->assertSessionHasErrors('rules.0.value');
        $this->post($url, [...$agreement, 'rules' => [['event' => 'revenue', 'type' => 'fixed'] + $rule]])->assertSessionHasErrors('rules.0.value');
        $this->post($url, [...$agreement, 'rules' => [$rule]])->assertRedirect()->assertSessionHasNoErrors();
        $a = $this->in($t, fn () => $p->agreements()->sole());
        $this->get("{$url}/{$a->ulid}/file")->assertOk();
        $this->get($this->url($t, "/app/partners/{$p->ulid}"))->assertOk()->assertSee('GF-1')->assertSee('12.5 %');
        $this->put("{$url}/{$a->ulid}/end", ['ends_on' => '2020-01-01'])->assertSessionHas('error');
        $this->delete("{$url}/{$a->ulid}")->assertRedirect();
        $this->assertSame(0, $this->in($t, fn () => $p->agreements()->count()));
        $this->get($this->url($t, "/app/partners/{$p->ulid}/edit"))->assertOk()->assertSee('Gulberg Franchise');
    }

    public function test_another_company_cannot_reach_a_partner(): void
    {
        $f = $this->franchise([['event' => 'booking', 'type' => 'fixed', 'value' => '10']]);
        $other = $this->tenant('bravo');
        $this->signIn($other, $this->owner($other))->get($this->url($other, "/app/partners/{$f->ulid}"))->assertNotFound();
        $this->get($this->url($other, '/app/partners'))->assertOk()->assertDontSee('Franchise FR1');
    }
}
