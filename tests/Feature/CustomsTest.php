<?php

namespace Tests\Feature;

use App\Modules\Billing\Entitlements;
use App\Modules\Branches\Models\Branch;
use App\Modules\Customs\Customs;
use App\Modules\Customs\Models\CustomsDeclaration;
use App\Modules\Customs\Models\DutyRate;
use App\Modules\Customs\Models\RestrictedCommodity;
use App\Modules\Pricing\Models\ExchangeRate;
use App\Modules\Pricing\PriceBook;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Api;
use Tests\Support\Finance;
use Tests\TestCase;

/** Shipments to other countries: what customs needs before a parcel may leave. */
class CustomsTest extends TestCase
{
    use Api, Finance, RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant(plan: 'Business');
        $this->branch = $this->branch($this->tenant, 'LHE');
        $this->prices($this->tenant, [['weight_to' => '5', 'amount' => '350']], ['fuel' => '7.5'], ['scope' => null]);
        $this->in($this->tenant, fn () => DB::table('service_types')->where('tenant_id', $this->tenant->id)->update(['scope' => 'both']));
    }

    /** @return array<string, mixed> */
    private function goods(array $change = [], array $item = []): array
    {
        return [...['incoterm' => 'DAP', 'reason' => 'sale', 'currency' => 'PKR', 'items' => [
            [...['description' => 'Cotton T-shirts', 'hs_code' => '6109.10.00', 'origin' => 'PK', 'quantity' => 3, 'weight' => '1.2', 'unit_value' => '900'], ...$item],
            ['description' => 'Leather belts', 'hs_code' => '420330', 'origin' => 'CN', 'quantity' => 2, 'weight' => '0.6', 'unit_value' => '1200.50'],
        ]], ...$change];
    }

    private function abroad(array $change = []): Shipment
    {
        return $this->ready($this->tenant, $this->branch, array_replace_recursive(['receiver' => ['country' => 'AE', 'city' => 'Dubai'], 'destination_branch' => $this->branch->ulid], $change));
    }

    /** Rules are read once per request; the test goes on in the same process. */
    private function nextRequest(): void
    {
        app()->forgetScopedInstances();
        collect(app('router')->getRoutes())->each->flushController();
    }

    private function leave(Shipment $s): void
    {
        $this->move($this->tenant, $s, 'out_for_delivery', $this->branch);
    }

    public function test_a_parcel_for_another_country_leaves_only_with_a_declaration(): void
    {
        $t = $this->tenant;
        $s = $this->abroad();
        $this->refused('Missing: the customs declaration', $t, fn () => $this->leave($s));
        $url = $this->url($t, "/app/shipments/{$s->ulid}");
        $this->signIn($t, $this->owner($t))->get($url)->assertOk()->assertSee('Cannot leave yet');
        $this->get("{$url}/customs")->assertOk()->assertSee('Missing: the customs declaration')->assertSee('Books');
        $this->put("{$url}/customs", ['items' => []])->assertSessionHasErrors(['items', 'incoterm']);
        $this->put("{$url}/customs", $this->goods(item: ['hs_code' => '61']))->assertSessionHasErrors('items.0.hs_code');
        $this->put("{$url}/customs", $this->goods(item: ['weight' => '9']))->assertSessionHas('error');
        $this->assertSame(0, $this->in($t, fn () => CustomsDeclaration::query()->count()));
        $this->put("{$url}/customs", $this->goods())->assertRedirect("{$url}/customs")->assertSessionHasNoErrors();
        $this->get("{$url}/customs")->assertOk()->assertSee('PKR 5,101.00')->assertSee('nothing can be estimated')->assertDontSee('Missing:');

        foreach (['commercial-invoice', 'customs-declaration'] as $paper) {
            $this->get("{$url}/customs/{$paper}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }

        $html = $this->in($t, fn () => view('customs._paper', ['number' => 'X', 'title' => 'T', 'date' => 'D', 'closing' => 'C', 'company' => $t, 's' => $s, 'd' => CustomsDeclaration::query()->with('items')->sole()])->render());
        $this->assertStringContainsString('PKR 2,700.00', $html);
        $this->assertStringContainsString('PKR 5,101.00', $html);
        $this->assertStringContainsString('1.8 kg', $html);

        $this->leave($s);
        $this->put("{$url}/customs", $this->goods())->assertSessionHas('error', fn ($e) => str_contains($e, 'has left'));
        $this->get("{$url}/customs")->assertOk()->assertSee('can no longer be changed');
    }

    public function test_a_parcel_within_the_country_needs_nothing(): void
    {
        $s = $this->ready($this->tenant, $this->branch);
        $this->signIn($this->tenant, $this->owner($this->tenant))->get($this->url($this->tenant, "/app/shipments/{$s->ulid}/customs"))->assertNotFound();
        $this->leave($s);
        $this->assertSame('out_for_delivery', $s->refresh()->category->value);
    }

    public function test_restricted_goods_are_refused_or_need_a_document(): void
    {
        Storage::fake();
        $t = $this->tenant;
        $this->signIn($t, $this->owner($t))->get($page = $this->url($t, '/app/operations/customs'))->assertOk()->assertSee('No rules yet');
        $this->post("{$page}/goods", ['by' => 'word', 'word' => 'perfume*', 'action' => 'refuse', 'note' => 'Flammable.'])->assertSessionHasNoErrors();
        $this->post("{$page}/goods", ['country' => 'AE', 'by' => 'code', 'hs_prefix' => '42.03', 'action' => 'refuse'])->assertSessionHasNoErrors();
        $this->post("{$page}/goods", ['country' => 'AE', 'by' => 'code', 'hs_prefix' => '6109', 'action' => 'document', 'document' => 'Certificate of origin'])->assertSessionHasNoErrors();
        $this->post("{$page}/goods", ['by' => 'word', 'action' => 'document'])->assertSessionHasErrors(['word', 'document']);
        $this->get($page)->assertOk()->assertSee('HS code 4203')->assertSee('Certificate of origin');
        $this->nextRequest();

        // By word when booking, wherever it goes, but not inside the country and not for a part of another word.
        $this->refused('Two perfumes cannot be sent: “perfume*” is not allowed for every country. Flammable.', $t, fn () => $this->abroad(['pieces' => [['contents' => 'Two perfumes']]]));
        $this->ready($t, $this->branch, ['pieces' => [['contents' => 'Two perfumes']]]);
        $s = $this->abroad(['pieces' => [['contents' => 'superperfumed soap']]]);

        // By code when declaring, and again when leaving, because rules can come later.
        $url = $this->url($t, "/app/shipments/{$s->ulid}/customs");
        $this->put($url, $this->goods())->assertSessionHas('error', fn ($e) => str_contains($e, 'HS code 4203'));
        $goods = $this->goods();
        $goods['items'] = [$goods['items'][0]];
        $this->put($url, $goods)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->refused('Missing: Certificate of origin', $t, fn () => $this->leave($s));
        $this->post("{$url}/documents", ['name' => 'Certificate of origin', 'file' => UploadedFile::fake()->create('origin.pdf', 10, 'application/pdf')])->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertSee('origin.pdf')->assertDontSee('Missing:');
        $rule = $this->in($t, fn () => RestrictedCommodity::create(['country' => 'AE', 'word' => 'cotton']));
        $this->nextRequest();
        $this->refused('“cotton” is not allowed for United Arab Emirates', $t, fn () => $this->leave($s));
        $this->get($url)->assertOk()->assertSee('is not allowed');
        $this->delete("{$page}/goods/{$rule->ulid}")->assertRedirect();
        $this->nextRequest();
        $this->leave($s);
        $this->assertSame('out_for_delivery', $s->refresh()->category->value);
    }

    public function test_duties_are_estimated_from_the_longest_code_and_the_allowance(): void
    {
        $t = $this->tenant;
        $this->signIn($t, $this->owner($t));
        $page = $this->url($t, '/app/operations/customs/rates');
        $this->post($page, ['to' => 'AE', 'duty_percent' => '5', 'tax_percent' => '5'])->assertSessionHasNoErrors();
        $this->post($page, ['to' => 'AE', 'duty_percent' => '6', 'tax_percent' => '5'])->assertSessionHasErrors('prefix');
        $this->post($page, ['to' => 'AE', 'prefix' => '6109', 'duty_percent' => '10', 'tax_percent' => '5'])->assertSessionHasNoErrors();
        $s = $this->abroad();
        $estimate = fn (array $goods) => $this->in($t, function () use ($s, $goods) {
            $goods['items'][0]['hs_code'] = '61091000';

            return app(Customs::class)->estimate(app(Customs::class)->declare($s, null, $goods)->load('items', 'shipment'), new PriceBook($this->context()));
        });
        // Shirts 2700: duty 270, tax 5 % of 2970 = 148.50. Belts 2401: duty 120.05, tax 5 % of 2521.05 = 126.0525.
        $e = $estimate($this->goods());
        $this->assertSame(['390.0500', '274.5500', 'receiver', [], false], [$e['duty']->amount(), $e['tax']->amount(), $e['payer'], $e['unknown'], $e['free']]);
        $this->assertSame('sender', $estimate($this->goods(['incoterm' => 'DDP']))['payer']);

        // The allowance is in the money of the company, whatever the declaration is in.
        $this->in($t, fn () => ExchangeRate::create(['base_currency' => 'PKR', 'currency' => 'USD', 'rate' => '280', 'effective_on' => '2020-01-01']));
        $this->in($t, fn () => DutyRate::query()->update(['allowance' => '5101']));
        $this->assertTrue($estimate($this->goods())['free']);
        $e = $estimate($this->goods(['currency' => 'USD']));
        $this->assertSame(['390.0500', false], [$e['duty']->amount(), $e['free']]);
        $this->assertSame('USD', $e['duty']->currency);

        // Counted on the shipping too: freight 350 and fuel 26.25 are shared by value.
        $this->in($t, fn () => DutyRate::query()->update(['allowance' => '0', 'on_freight' => true, 'tax_percent' => '0', 'duty_percent' => '10']));
        $this->assertSame('547.7300', $estimate($this->goods())['duty']->amount());
        $this->get($this->url($t, "/app/shipments/{$s->ulid}/customs"))->assertOk()->assertSee('This is only an estimate');
    }

    public function test_a_plan_without_it_can_neither_quote_nor_book(): void
    {
        $t = $this->tenant;
        DB::table('plan_features')->where('feature_key', 'international')->update(['value' => 0]);
        app()->forgetInstance(Entitlements::class);
        $this->refused('not switched on', $t, fn () => $this->abroad());
        $input = $this->bookingInput($t, $this->branch, ['receiver' => ['country' => 'AE']]);
        $this->signIn($t, $this->owner($t))->postJson($this->url($t, '/app/shipments/quote'), $input)->assertStatus(422)->assertSee('not switched on');
        $this->get($this->url($t, '/app/operations/customs'))->assertOk()->assertSee('does not include');
        $this->book($t, $this->branch);
    }

    public function test_merchants_declare_their_own_parcels_on_screen_and_by_api(): void
    {
        $t = $this->tenant;
        $merchant = $this->merchant($t);
        $s = $this->abroad(['merchant' => $merchant->ulid]);
        $other = $this->abroad();
        $user = $this->portalUser($t, $merchant);
        $portal = fn (Shipment $s) => $this->url($t, "/merchant/shipments/{$s->ulid}/customs");
        $this->signIn($t, $user)->get($this->url($t, "/merchant/shipments/{$s->ulid}"))->assertOk()->assertSee('Cannot leave yet');
        $this->get($portal($s))->assertOk();
        $this->get($portal($other))->assertNotFound();
        $this->put($portal($other), $this->goods())->assertNotFound();
        $this->put($portal($s), $this->goods())->assertRedirect($portal($s));

        $this->key($t, $merchant);
        $this->api($t, 'GET', "/shipments/{$s->tracking_no}/customs")->assertOk()->assertJsonPath('data.missing', [])->assertJsonPath('data.declaration.total.amount', '5101.0000');
        $this->api($t, 'PUT', "/shipments/{$s->tracking_no}/customs", $this->goods(['incoterm' => 'DDP']))->assertOk()->assertJsonPath('data.declaration.incoterm', 'DDP')->assertJsonPath('data.estimate.payer', 'sender');
        $this->api($t, 'PUT', "/shipments/{$s->tracking_no}/customs", $this->goods(['value' => 1]))->assertStatus(422);
        $this->api($t, 'GET', "/shipments/{$other->tracking_no}/customs")->assertNotFound();
        $this->api($t, 'GET', "/shipments/{$s->tracking_no}/customs/commercial-invoice")->assertOk();

        $booking = ['service' => 'STD', 'receiver' => ['name' => 'Omar', 'phone' => '+971 50 1234567', 'line1' => '1 Creek Road', 'city' => 'Dubai', 'country' => 'AE'], 'pieces' => [['weight' => 2, 'contents' => 'Clothes']], 'customs' => $this->goods()];
        $number = $this->api($t, 'POST', '/shipments', $booking)->assertCreated()->json('data.number');
        $this->api($t, 'GET', "/shipments/{$number}/customs")->assertOk()->assertJsonPath('data.missing', []);
        $booking['customs']['items'][0]['hs_code'] = 'x';
        $this->api($t, 'POST', '/shipments', $booking)->assertStatus(422)->assertJsonStructure(['errors' => ['customs.items.0.hs_code']]);
    }
}
