<?php

namespace Tests\Feature;

use App\Modules\Billing\Models\PlanFeature;
use App\Modules\Branches\Models\Branch;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\SlaCompliance;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\StatusMachine;
use App\Modules\Sla\Models\ShipmentSla;
use App\Modules\Sla\Models\SlaPolicy;
use App\Modules\Support\Models\ClosedDay;
use App\Modules\Support\Models\SupportSettings;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\Network;
use Tests\TestCase;

class SlaTest extends TestCase
{
    use Network, RefreshDatabase;

    private Tenant $t;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2027-03-01 10:00'); // a Monday
        $this->platformReady();
        $this->t = $this->tenant();
        $this->rates($this->t);
        $this->branch = $this->branch($this->t, 'LHE');
        $this->in($this->t, function () {
            SupportSettings::current()->update(['working_hours' => [...array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat'], ['09:00', '17:00']), 'sun' => null]]);
            ClosedDay::create(['day' => '2027-03-03', 'name' => 'Holiday']);
        });
    }

    private function at(string $local): void
    {
        $this->travelTo(Carbon::parse($local, 'Asia/Karachi')->utc());
    }

    private function policy(array $values = []): SlaPolicy
    {
        return $this->in($this->t, fn () => SlaPolicy::create(['name' => 'Standard', 'kind' => 'delivery', 'starts' => 'booking', 'hours' => 48, 'skip_holds' => true, 'skip_closed_days' => true, 'is_active' => true, ...$values]));
    }

    private function promise(Shipment $s, string $kind = 'delivery'): ShipmentSla
    {
        return $this->in($this->t, fn () => ShipmentSla::query()->where('shipment_id', $s->id)->where('kind', $kind)->firstOrFail());
    }

    private function due(Shipment $s, string $kind = 'delivery'): ?string
    {
        return $this->promise($s, $kind)->due_at?->copy()->setTimezone('Asia/Karachi')->format('D H:i');
    }

    public function test_a_parcel_gets_the_rule_that_names_it_most_exactly_and_keeps_it(): void
    {
        $service = $this->in($this->t, fn () => ServiceType::query()->where('code', 'STD')->firstOrFail());
        $this->policy();
        $exact = $this->policy(['name' => 'Service', 'hours' => 10, 'service_type_id' => $service->id]);
        $this->policy(['name' => 'Abroad', 'hours' => 5, 'to_country' => 'AE']);
        $this->policy(['name' => 'Old', 'hours' => 1, 'service_type_id' => $service->id, 'is_active' => false]);
        $s = $this->book($this->t, $this->branch);
        $this->assertSame([$exact->id, 10, 'running'], [$this->promise($s)->sla_policy_id, $this->promise($s)->hours, $this->promise($s)->state]);
        $this->in($this->t, fn () => $exact->update(['hours' => 99]));
        $this->move($this->t, $s, 'received_origin', $this->branch);
        $this->assertSame('Mon 20:00', $this->due($s));
    }

    public function test_the_clock_leaves_out_closed_days_and_holds(): void
    {
        $this->policy();
        $this->policy(['name' => 'All days', 'kind' => 'attempt', 'starts' => 'received', 'hours' => 24, 'skip_holds' => false, 'skip_closed_days' => false]);
        $s = $this->book($this->t, $this->branch, ['destination_branch' => $this->branch->ulid]);
        $this->assertSame('Thu 10:00', $this->due($s)); // Wednesday is a holiday.
        $this->assertSame('waiting', $this->promise($s, 'attempt')->state);
        $this->at('2027-03-01 14:00');
        $this->scanIn($this->t, $this->branch, $s);
        $this->assertSame('Tue 14:00', $this->due($s, 'attempt'));

        // On hold from Tuesday 12:00 to Thursday 9:00: 12 hours of Tuesday and 9 of Thursday.
        $this->at('2027-03-02 12:00');
        $this->move($this->t, $s, 'on_hold', $this->branch);
        $this->assertSame(['held', 'running'], [$this->promise($s)->state, $this->promise($s, 'attempt')->state]);
        $this->at('2027-03-04 09:00');
        $this->artisan('sla:watch');
        $this->assertNull($this->promise($s)->breached_at);
        $this->assertNotNull($first = $this->promise($s, 'attempt')->breached_at);
        $this->move($this->t, $s, 'received_origin', $this->branch);
        $this->assertSame([21 * 60, 'Fri 07:00'], [$this->promise($s)->held_minutes, $this->due($s)]);
        $this->assertTrue($first->equalTo($this->promise($s, 'attempt')->breached_at), 'Written down once.');
    }

    public function test_results_end_it_and_a_correction_starts_it_again(): void
    {
        $this->policy(['hours' => 24]);
        $this->policy(['name' => 'Attempt', 'kind' => 'attempt', 'hours' => 8]);
        [$good, $bad, $gone] = [$this->ready($this->t, $this->branch), $this->ready($this->t, $this->branch), $this->book($this->t, $this->branch)];
        $this->move($this->t, $gone, 'cancelled');
        $rider = $this->rider($this->t, $this->branch);
        $this->at('2027-03-01 12:00');
        $this->sendOut($this->t, $rider, $good, $bad);
        $this->handOver($this->t, $good);
        $this->fails($this->t, $bad, 'unavailable');
        $this->assertSame(['met', 'met', 'running', 'met', 'void'], [$this->promise($good)->state, $this->promise($good, 'attempt')->state, $this->promise($bad)->state, $this->promise($bad, 'attempt')->state, $this->promise($gone)->state]);

        // It was handed to the wrong person after all.
        $this->in($this->t, fn () => app(StatusMachine::class)->correct($good, $this->owner($this->t), 'Wrong person', (string) Str::uuid()));
        $this->assertSame(['running', null], [$this->promise($good)->state, $this->promise($good)->ended_at]);
        $this->at('2027-03-02 10:01');
        $this->artisan('sla:watch');
        $this->assertNotNull($this->promise($good)->breached_at);

        $this->signIn($this->t, $this->owner($this->t));
        $this->get($this->url($this->t, '/app/promises?view=late'))->assertOk()->assertSee($good->tracking_no)->assertSee($bad->tracking_no)->assertDontSee($gone->tracking_no);
        $this->get($this->url($this->t, "/app/shipments/{$good->ulid}"))->assertSee('within 24 hours')->assertSee('Missed');
    }

    public function test_the_report_counts_what_was_due(): void
    {
        $this->policy(['hours' => 24, 'skip_closed_days' => false]);
        $parcels = array_map(fn () => $this->ready($this->t, $this->branch), range(1, 4));
        [$kept, $late, , $held] = $parcels; // The third stays at the branch.
        $cancelled = $this->book($this->t, $this->branch);
        $this->sendOut($this->t, $this->rider($this->t, $this->branch), $kept, $late);
        $this->move($this->t, $cancelled, 'cancelled');
        $this->move($this->t, $held, 'on_hold', $this->branch);
        $this->at('2027-03-02 09:00');
        $this->handOver($this->t, $kept);
        $this->at('2027-03-02 13:00');
        $this->handOver($this->t, $late);
        // Of five: one in time, one three hours late, one still open. The cancelled one and the one on hold do not count.
        $rows = fn (Tenant $t) => $this->in($t, fn () => [...(new SlaCompliance)->rows(ReportFilters::make($this->owner($t), ['from' => '2027-03-01', 'to' => '2027-03-02']))]);
        $this->assertSame(['promise' => 'Standard', 'what' => 'Delivered', 'due' => 3, 'kept' => 1, 'missed' => 2, 'open' => 1, 'share' => '33.3%', 'delay' => '3.0'], $rows($this->t)[0]);
        $this->assertSame([], $rows($this->tenant('beta')));

        $this->signIn($this->t, $this->owner($this->t));
        $this->get($this->url($this->t, '/app/reports/sla'))->assertNotFound();
        PlanFeature::query()->where('feature_key', 'advanced_reports')->update(['value' => 1]);
        $this->get($this->url($this->t, '/app/reports/sla'))->assertOk()->assertSee('Promises kept');
        $this->get($this->url($this->t, '/app/reports/franchises'))->assertOk();
    }

    public function test_rules_are_kept_by_those_who_may(): void
    {
        $this->signIn($this->t, $this->owner($this->t));
        $this->post($this->url($this->t, '/app/promises/rules'), ['name' => 'Lahore', 'kind' => 'delivery', 'starts' => 'received', 'hours' => 24, 'to_country' => 'PK', 'skip_holds' => 1, 'is_active' => 1])->assertRedirect();
        $policy = $this->in($this->t, fn () => SlaPolicy::query()->sole());
        $this->assertSame([true, false, 'PK'], [$policy->skip_holds, $policy->skip_closed_days, $policy->to_country]);
        $this->get($this->url($this->t, '/app/promises/rules'))->assertSee('Lahore')->assertSee('to Pakistan');
        $this->get($this->url($this->t, "/app/promises/rules/{$policy->ulid}"))->assertOk();
        $this->put($this->url($this->t, "/app/promises/rules/{$policy->ulid}"), ['name' => 'Lahore', 'kind' => 'delivery', 'starts' => 'received', 'hours' => 0])->assertSessionHasErrors('hours');

        $other = $this->tenant('beta');
        $this->signIn($other, $this->owner($other));
        $this->get($this->url($other, "/app/promises/rules/{$policy->ulid}"))->assertNotFound();
        $this->signIn($this->t, $this->staff($this->t, 'branch_manager', 'Wali'));
        $this->post($this->url($this->t, '/app/promises/rules'), ['name' => 'x'])->assertForbidden();
    }
}
