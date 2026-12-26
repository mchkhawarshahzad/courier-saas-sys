<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\Operations;
use Tests\TestCase;

class BranchScopeTest extends TestCase
{
    use Operations, RefreshDatabase;

    private Tenant $tenant;

    private Branch $north;

    private Branch $lahore;

    private Branch $karachi;

    private Shipment $local;

    private Shipment $between;

    private Shipment $far;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->rates($this->tenant);
        $this->north = $this->branch($this->tenant, 'NTH', 'Islamabad');
        $this->lahore = $this->branch($this->tenant, 'LHE', 'Lahore', $this->north);
        $this->karachi = $this->branch($this->tenant, 'KHI', 'Karachi');
        $this->local = $this->book($this->tenant, $this->lahore, ['receiver' => ['name' => 'Local Lina', 'city' => 'Lahore']]);
        $this->between = $this->book($this->tenant, $this->lahore, ['receiver' => ['name' => 'Between Basit']]);
        $this->far = $this->book($this->tenant, $this->karachi, ['receiver' => ['name' => 'Far Farid']]);
        $this->user = $this->staff($this->tenant, 'branch_manager', 'Bina Manager');
    }

    private function seen(): array
    {
        $html = $this->call_('get', $this->url($this->tenant, '/app/shipments'))->assertOk()->getContent();

        return array_values(array_filter(['Local Lina', 'Between Basit', 'Far Farid'], fn ($n) => str_contains($html, $n)));
    }

    public function test_people_see_the_shipments_of_their_branches(): void
    {
        $this->signIn($this->tenant, $this->user);
        $this->assertSame([], $this->seen()); // no branch, nothing at all
        $this->assign($this->tenant, $this->user, [$this->karachi->ulid => 'branch']);
        $this->assertSame(['Between Basit', 'Far Farid'], $this->seen()); // on its way here counts
        $this->assign($this->tenant, $this->user, [$this->north->ulid => 'branch']);
        $this->assertSame([], $this->seen());
        $this->assign($this->tenant, $this->user, [$this->north->ulid => 'region']);
        $this->assertSame(['Local Lina', 'Between Basit'], $this->seen());
    }

    public function test_every_other_way_in_is_closed_too(): void
    {
        $this->assign($this->tenant, $this->user, [$this->lahore->ulid => 'branch']);
        $this->signIn($this->tenant, $this->user);
        $url = fn (string $path) => $this->url($this->tenant, $path);
        $this->call_('get', $url("/app/shipments/{$this->between->ulid}"))->assertOk();

        foreach (["/app/shipments/{$this->far->ulid}", "/app/shipments/{$this->far->ulid}/edit", "/app/shipments/print/labels?s[]={$this->far->ulid}", "/app/branches/{$this->karachi->ulid}", "/app/branches/{$this->karachi->ulid}/edit"] as $path) {
            $status = $this->call_('get', $url($path))->getStatusCode();
            $this->assertContains($status, [403, 404], $path);
        }

        $this->call_('post', $url("/app/shipments/{$this->far->ulid}/status"), ['to' => 'received_origin', 'from' => 'booked', 'operation_id' => (string) Str::uuid()])->assertNotFound();
        $this->call_('get', $url('/app/search?q=Farid'))->assertOk()->assertDontSee('Farid');
        $this->call_('get', $url('/app/reports/booking'))->assertOk()->assertSee($this->between->tracking_no)->assertDontSee($this->far->tracking_no);
        $this->call_('get', $url("/app/reports/booking?branch={$this->karachi->ulid}"))->assertDontSee($this->far->tracking_no);
        $this->call_('get', $url('/app/reports/branches'))->assertSee('LHE office')->assertDontSee('KHI office');
        $this->call_('get', $url('/app/branches'))->assertDontSee('KHI office');
        $results = $this->call_('post', $url('/app/shipments/update-many'), ['numbers' => $this->far->tracking_no, 'to' => 'on_hold', 'remarks' => 'x', 'operation_id' => (string) Str::uuid()])->baseResponse->getSession()->get('results');
        $this->assertFalse($results[0][1]);
    }

    public function test_merchants_follow_their_home_branch(): void
    {
        $everyone = $this->merchant($this->tenant, ['business_name' => 'Open Shop']);
        $away = $this->merchant($this->tenant, ['business_name' => 'Karachi Shop', 'branch_id' => $this->karachi->id]);
        $this->assign($this->tenant, $this->user, [$this->lahore->ulid => 'branch']);
        $this->signIn($this->tenant, $this->user);
        $this->call_('get', $this->url($this->tenant, '/app/merchants'))->assertOk()->assertSee('Open Shop')->assertDontSee('Karachi Shop');
        $this->call_('get', $this->url($this->tenant, "/app/merchants/{$away->ulid}"))->assertNotFound();
        $this->call_('get', $this->url($this->tenant, "/app/merchants/{$everyone->ulid}"))->assertOk();
    }

    public function test_nobody_hands_out_branches_they_do_not_see(): void
    {
        $role = $this->in($this->tenant, function () {
            $role = Role::create(['name' => 'Team lead']);
            $role->setPermissions(['users.view', 'users.update', 'branches.view']);

            return $role;
        });
        $lead = $this->staff($this->tenant, 'cashier', 'Lead');
        $this->in($this->tenant, fn () => $lead->setRoles([$role]));
        $colleague = $this->staff($this->tenant, 'cashier', 'Colleague');
        $this->in($this->tenant, fn () => $colleague->setRoles([$role]));
        $this->assign($this->tenant, $lead, [$this->lahore->ulid => 'branch']);
        $this->assign($this->tenant, $colleague, [$this->karachi->ulid => 'branch']);
        $this->signIn($this->tenant, $lead);
        $save = fn (array $branches) => $this->call_('put', $this->url($this->tenant, "/app/staff/{$colleague->ulid}"), ['name' => 'Colleague', 'email' => $colleague->email, 'roles' => [$role->ulid], 'branches' => $branches]);
        $of = fn () => \DB::table('branch_user')->where('user_id', $colleague->id)->orderBy('branch_id')->pluck('branch_id')->all();
        $save([$this->north->ulid => 'region'])->assertSessionHas('error');
        $save([$this->lahore->ulid => 'branch'])->assertSessionHas('status');
        // The colleague's other branch was not on this person's form and stays.
        $this->assertSame([$this->lahore->id, $this->karachi->id], $of());
    }

    public function test_another_companys_records_do_not_exist(): void
    {
        $other = $this->tenant('beta');
        $this->signIn($other, $this->owner($other));

        foreach (["/app/shipments/{$this->far->ulid}", "/app/branches/{$this->karachi->ulid}"] as $path) {
            $this->call_('get', $this->url($other, $path))->assertNotFound();
        }

        $this->call_('get', $this->url($other, '/track?n='.$this->far->tracking_no))->assertOk()->assertSee('We do not know this number');
    }
}
