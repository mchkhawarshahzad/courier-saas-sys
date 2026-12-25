<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\Models\ServiceType;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Operations;
use Tests\TestCase;

/** Branches, merchants, services and rates through their screens. */
class NetworkTest extends TestCase
{
    use Operations, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant('alpha', 'Starter'); // 3 branches
        $this->signIn($this->tenant, $this->owner($this->tenant));
    }

    private function form(string $code, array $change = []): array
    {
        return ['code' => $code, 'name' => "{$code} office", 'type' => 'branch', 'line1' => '1 Main Road', 'city' => 'Lahore', 'country' => 'PK', ...$change];
    }

    public function test_branches_are_created_changed_and_closed(): void
    {
        $url = $this->url($this->tenant, '/app/branches');
        $this->call_('post', $url, $this->form('lhe', ['hours' => ['mon' => ['open' => '09:00', 'close' => '17:00']], 'coverage' => [['country' => 'PK', 'city' => 'Lahore', 'delivery' => '1']]]))->assertSessionHasNoErrors();
        $lahore = $this->in($this->tenant, fn () => Branch::query()->with('coverage')->firstOrFail());
        $this->assertSame(['LHE', '09:00', null, false], [$lahore->code, $lahore->opening_hours['mon'][0], $lahore->opening_hours['tue'], $lahore->coverage[0]->pickup]);
        $this->call_('post', $url, $this->form('LHE'))->assertSessionHasErrors('code');
        $this->call_('post', $url, $this->form('AAA', ['hours' => ['mon' => ['open' => '17:00', 'close' => '09:00']]]))->assertSessionHasErrors('hours.mon.close');
        $this->call_('post', $url, $this->form('KHI', ['parent' => $lahore->ulid]))->assertSessionHas('status');
        $karachi = $this->in($this->tenant, fn () => Branch::query()->where('code', 'KHI')->firstOrFail());
        // No circles.
        $this->call_('put', "{$url}/{$lahore->ulid}", $this->form('LHE', ['parent' => $karachi->ulid]))->assertSessionHas('error');
        $this->call_('post', $url, $this->form('CCC'))->assertSessionHas('status');
        $this->call_('post', $url, $this->form('DDD'))->assertSessionHas('error'); // plan limit

        $this->rates($this->tenant);
        $this->move($this->tenant, $this->book($this->tenant, $karachi, ['destination_branch' => $lahore->ulid]), 'received_origin', $karachi);
        $this->call_('put', "{$url}/{$karachi->ulid}/active", ['active' => 0])->assertSessionHas('error'); // holds a parcel
        $this->in($this->tenant, fn () => Branch::query()->where('code', 'CCC')->firstOrFail());
        $closed = $this->in($this->tenant, fn () => Branch::query()->where('code', 'CCC')->firstOrFail());
        $this->call_('put', "{$url}/{$closed->ulid}/active", ['active' => 0])->assertSessionHas('status');
        $this->call_('post', $url, $this->form('DDD'))->assertSessionHas('status'); // a closed branch frees its place
        $this->call_('get', "{$url}/{$karachi->ulid}")->assertOk()->assertSee('In stock');
    }

    public function test_merchants_wait_for_someone_who_may_decide(): void
    {
        $branch = $this->branch($this->tenant, 'LHE');
        $form = ['business_name' => 'Bright Books', 'contact_name' => 'Omar', 'phone' => '+92 300 1234567', 'line1' => '1 Road', 'city' => 'Lahore', 'country' => 'PK', 'billing_type' => 'account'];
        $officer = $this->staff($this->tenant, 'branch_manager');
        $this->assign($this->tenant, $officer, [$branch->ulid => 'branch']);
        $this->signIn($this->tenant, $officer);
        $url = $this->url($this->tenant, '/app/merchants');
        $may = $this->in($this->tenant, fn () => $officer->fresh()->hasPermission('merchants.approve'));
        $this->assertFalse($may);
        $this->call_('post', $url, $form)->assertSessionHasErrors('branch'); // only for a branch of their own
        $this->call_('post', $url, [...$form, 'branch' => $branch->ulid])->assertSessionHasNoErrors();
        $merchant = $this->in($this->tenant, fn () => Merchant::query()->firstOrFail());
        $this->assertSame(['pending', 'M00001'], [$merchant->status->value, $merchant->code]);
        $decide = "{$url}/{$merchant->ulid}/status";
        $this->call_('put', $decide, ['status' => 'active'])->assertForbidden();
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $this->call_('put', $decide, ['status' => 'rejected'])->assertSessionHasErrors('reason');
        $this->call_('put', $decide, ['status' => 'active'])->assertSessionHas('status');
        $this->call_('put', $decide, ['status' => 'rejected', 'reason' => 'x'])->assertSessionHas('error'); // not a step from active
        $this->call_('put', $decide, ['status' => 'suspended', 'reason' => 'Unpaid'])->assertSessionHas('status');
        $this->call_('get', "{$url}/{$merchant->ulid}")->assertOk()->assertSee('Unpaid')->assertSee('Restore');
    }

    public function test_services_rates_charges_and_numbers_are_checked(): void
    {
        $url = $this->url($this->tenant, '/app/operations');
        $this->call_('post', "{$url}/services", ['code' => 'same-day', 'name' => 'Same day', 'scope' => 'domestic', 'transit_hours' => 8, 'volumetric_divisor' => 5000, 'is_active' => '1'])->assertSessionHasNoErrors();
        $service = $this->in($this->tenant, fn () => ServiceType::query()->where('code', 'SAME-DAY')->firstOrFail());
        $rates = "{$url}/services/{$service->ulid}/rates/domestic";
        $this->call_('put', $rates, ['slabs' => [['weight_to' => '1', 'amount' => '100'], ['weight_to' => '1.000', 'amount' => '120']]])->assertSessionHas('error');
        $this->call_('put', $rates, ['slabs' => [['weight_to' => '', 'amount' => '100'], ['weight_to' => '', 'amount' => '120']]])->assertSessionHas('error');
        $this->call_('put', $rates, ['slabs' => [['weight_to' => '5', 'amount' => '-1']]])->assertSessionHasErrors('slabs.0.amount');
        $this->call_('put', $rates, ['slabs' => [['weight_to' => '5', 'amount' => '100.50'], ['weight_to' => '', 'amount' => '100.50', 'per_extra_kg' => '9.25']]])->assertSessionHas('status');
        $this->call_('get', "{$url}/services/{$service->ulid}")->assertOk()->assertSee('value="100.5"', false)->assertSee('value="9.25"', false);
        $this->call_('put', "{$url}/charges", ['weight_step' => '0.500', 'fuel_percent' => '101', 'insurance_percent' => '1', 'cod_fee_percent' => '1', 'cod_fee_minimum' => '0', 'tax_percent' => '15', 'tax_name' => 'VAT'])->assertSessionHasErrors('fuel_percent');
        $this->call_('put', "{$url}/numbers", ['tracking_pattern' => 'NO-COUNTER', 'awb_pattern' => '{SEQ:8}'])->assertSessionHasErrors('tracking_pattern');
        $this->call_('put', "{$url}/numbers", ['tracking_pattern' => 'kx{seq:6}{check}', 'awb_pattern' => '{SEQ:8}'])->assertSessionHas('status');
        $branch = $this->branch($this->tenant, 'LHE');
        $this->rates($this->tenant);
        $this->assertMatchesRegularExpression('/^KX\d{7}\z/', $this->book($this->tenant, $branch)->tracking_no);

        $this->signIn($this->tenant, $this->staff($this->tenant, 'booking_officer'));
        $this->call_('put', "{$url}/numbers", ['tracking_pattern' => 'A{SEQ:6}', 'awb_pattern' => '{SEQ:8}'])->assertForbidden();
    }
}
