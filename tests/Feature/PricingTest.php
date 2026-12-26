<?php

namespace Tests\Feature;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Pricing\Models\ExchangeRate;
use App\Modules\Pricing\Models\PriceZone;
use App\Modules\Pricing\Models\Promotion;
use App\Modules\Pricing\Models\RateCard;
use App\Modules\Pricing\Models\RateCardVersion;
use App\Modules\Pricing\Models\TaxRate;
use App\Modules\Pricing\NoRate;
use App\Modules\Pricing\PriceBook;
use App\Modules\Pricing\Quote;
use App\Modules\Pricing\Quoter;
use App\Modules\Pricing\RateCards;
use App\Modules\Pricing\Route;
use App\Modules\Shipments\Models\ServiceType;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Support\Operations;
use Tests\TestCase;

class PricingTest extends TestCase
{
    use Operations, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant('alpha');
    }

    /** tests/Fixtures/prices.json was calculated by a separate program from the rules in docs/MODULES.md. */
    public function test_the_table_of_priced_examples(): void
    {
        $cases = json_decode((string) file_get_contents(base_path('tests/Fixtures/prices.json')), true);
        $this->assertGreaterThanOrEqual(100, count($cases));

        $this->in($this->tenant, function () use ($cases) {
            $service = $this->standard();
            $service->update(['scope' => 'both']);
            foreach (['USD' => '278.5', 'JPY' => '1.85', 'KWD' => '905.25'] as $currency => $rate) {
                ExchangeRate::create(['base_currency' => 'PKR', 'currency' => $currency, 'rate' => $rate, 'effective_on' => '2020-01-01']);
            }
            $north = PriceZone::create(['name' => 'North']);
            foreach (['Gilgit', 'Skardu'] as $city) {
                $north->places()->create(['country' => 'PK', 'city' => $city]);
            }
            TaxRate::create(['name' => 'GST', 'percent' => '16', 'applies_to' => 'domestic']);
            TaxRate::create(['name' => 'Levy', 'percent' => '1.5']);
            TaxRate::create(['name' => 'Old', 'percent' => '50', 'valid_to' => '2020-12-31']);
            Promotion::create(['name' => 'Ten off', 'code' => 'TEN', 'kind' => 'percent', 'value' => '10', 'maximum' => '75', 'starts_on' => '2020-01-01']);
            Promotion::create(['name' => 'Flat', 'code' => 'FLAT', 'kind' => 'fixed', 'value' => '100', 'starts_on' => '2020-01-01']);
            $slab = fn (?string $to, string $amount, ?string $step = null, ?string $per = null) => ['weight_to' => $to, 'amount' => $amount, 'step' => $step, 'per_step' => $per];
            $rule = fn (array $r) => ['service' => $service->ulid, ...$r];
            $this->publish([
                $rule(['scope' => 'domestic', 'to_kind' => 'city', 'to_country' => 'PK', 'to_city' => 'Karachi', 'extra_piece' => '25', 'slabs' => [$slab('5', '410'), $slab('0.5', '180'), $slab(null, '410', '0.5', '37.5'), $slab('1', '220')]]),
                $rule(['scope' => 'domestic', 'to_kind' => 'zone', 'to_zone' => $north->ulid, 'minimum' => '300', 'slabs' => [$slab('1', '260'), $slab(null, '260', null, '55.25')]]),
                $rule(['scope' => 'domestic', 'from_kind' => 'city', 'from_country' => 'PK', 'from_city' => 'Lahore', 'to_kind' => 'country', 'to_country' => 'PK', 'free_km' => '50', 'per_km' => '1.35', 'extra_piece' => '10', 'minimum' => '200', 'slabs' => [$slab(null, '150', null, '20')]]),
                $rule(['scope' => 'international', 'to_kind' => 'country', 'to_country' => 'AE', 'extra_piece' => '300', 'slabs' => [$slab('0.5', '2400'), $slab(null, '2400', '0.5', '850')]]),
                $rule(['scope' => 'international', 'minimum' => '6000', 'slabs' => [$slab(null, '4000', '1', '1500')]]),
            ], [
                ['kind' => 'fuel', 'name' => 'Fuel surcharge', 'basis' => 'freight', 'value' => '7.25'],
                ['kind' => 'remote', 'name' => 'Remote area', 'basis' => 'fixed', 'value' => '120', 'zone' => $north->ulid],
                ['kind' => 'other', 'name' => 'Handling', 'basis' => 'kg', 'value' => '3.5', 'maximum' => '60', 'is_taxable' => false],
                ['kind' => 'cod', 'name' => 'Cash on delivery fee', 'basis' => 'cod', 'value' => '1.75', 'minimum' => '50', 'maximum' => '900'],
                ['kind' => 'insurance', 'name' => 'Insurance', 'basis' => 'value', 'value' => '0.8', 'minimum' => '15'],
            ]);
            $book = app(PriceBook::class);

            foreach ($cases as $i => $c) {
                $route = new Route(['city' => $c['from'][0], 'country' => $c['from'][1]], ['city' => $c['to'][0], 'country' => $c['to'][1]], $c['km']);
                $quote = app(Quoter::class)->quote($book, $service, $route, $c['pieces'], $c, $c['currency']);
                $this->assertSame([$c['expected']['chargeable'], $c['expected']['lines'], $c['expected']['total']],
                    [$quote->chargeableWeight, array_map(fn ($l) => [$l['kind'], $l['amount']->amount()], $quote->charges), $quote->total->amount()], "Example {$i}: ".json_encode($c));
            }
        });
    }

    public function test_a_published_version_never_changes_and_the_next_one_starts_on_its_day(): void
    {
        $first = $this->prices($this->tenant, [['weight_to' => null, 'amount' => '100']], []);
        $this->in($this->tenant, function () use ($first) {
            $cards = app(RateCards::class);
            $this->assertRefused(fn () => $cards->save($first, ['weight_step' => '1', 'rules' => [], 'surcharges' => []]), 'is published');
            $this->assertRefused(fn () => $cards->discard($first), 'is published');
            foreach ([fn () => $first->update(['weight_step' => '1']), fn () => $first->delete()] as $attempt) {
                try {
                    $attempt();
                    $this->fail('A published version was changed.');
                } catch (LogicException) {
                    $first->refresh();
                }
            }

            $next = $cards->draft($first->card);
            $this->assertSame($next->id, $cards->draft($first->card)->id, 'There is one draft at a time.');
            $this->assertSame('100.0000', $next->rules[0]->slabs[0]->amount, 'A draft starts as a copy.');
            $cards->save($next, ['weight_step' => '0.500', 'rules' => [['service' => $this->standard()->ulid, 'scope' => null, 'slabs' => [['weight_to' => null, 'amount' => '130']]]], 'surcharges' => []]);
            $this->assertSame('130.0000', $this->quote(only: $next->load('card', 'rules.slabs', 'surcharges'))->total->amount(), 'A draft can be tried.');
            $this->assertSame('100.0000', $this->quote()->total->amount(), 'A draft is not in force.');
            $day = now('Asia/Karachi')->addDays(3)->toDateString();
            $this->assertRefused(fn () => $cards->publish($next, null, now('Asia/Karachi')->subDay()->toDateString()), 'today or later');
            $cards->publish($next, null, $day);
            $this->assertSame(['scheduled', 'current'], [$next->state(), $first->refresh()->state()]);
            $this->assertSame('100.0000', $this->quote()->total->amount());
            $this->travel(3)->days();
            $this->assertSame('130.0000', $this->quote()->total->amount());
            $this->assertSame(['current', 'retired'], [$next->refresh()->state(), $first->refresh()->state()]);
            $this->travelBack();
            $third = $cards->draft($first->card->refresh());
            $this->assertRefused(fn () => $cards->publish($third, null, now('Asia/Karachi')->toDateString()), 'already planned');
        });
    }

    public function test_a_contract_comes_first_and_the_company_prices_fill_its_gaps(): void
    {
        $this->prices($this->tenant, [['weight_to' => null, 'amount' => '100']], []);
        $merchant = $this->merchant($this->tenant);
        $other = $this->merchant($this->tenant, ['business_name' => 'Bright Books']);
        $this->in($this->tenant, function () use ($merchant, $other) {
            $cards = app(RateCards::class);
            $card = $cards->create('Juniper contract', 'PKR', $merchant);
            $this->assertRefused(fn () => $cards->create('Second', 'PKR', $merchant), 'already has a contract');
            $cards->save($draft = $cards->draft($card), ['weight_step' => '0.500', 'surcharges' => [], 'rules' => [
                ['service' => $this->standard()->ulid, 'scope' => null, 'to_kind' => 'city', 'to_country' => 'PK', 'to_city' => 'Karachi', 'slabs' => [['weight_to' => null, 'amount' => '70']]],
            ]]);
            $cards->publish($draft, null, now('Asia/Karachi')->toDateString());
            $this->assertSame('70.0000', $this->quote(merchant: $merchant->id)->total->amount());
            $this->assertSame('100.0000', $this->quote(merchant: $merchant->id, to: 'Quetta')->total->amount());
            $this->assertSame('100.0000', $this->quote(merchant: $other->id)->total->amount());
            $this->assertSame('100.0000', $this->quote()->total->amount());
            $cards->setActive($card, false);
            $this->assertSame('100.0000', $this->quote(merchant: $merchant->id)->total->amount());
        });
    }

    public function test_promotions_run_in_their_time_and_stop_at_their_limit(): void
    {
        $this->prices($this->tenant, [['weight_to' => null, 'amount' => '100']], []);
        $lahore = $this->branch($this->tenant, 'LHE');
        $promotion = $this->in($this->tenant, function () {
            Promotion::create(['name' => 'Over', 'kind' => 'percent', 'value' => '50', 'starts_on' => '2020-01-01', 'ends_on' => '2020-02-01']);
            Promotion::create(['name' => 'Five off', 'kind' => 'fixed', 'value' => '5', 'starts_on' => '2020-01-01']);
            $this->assertRefused(fn () => $this->quote(terms: ['promo_code' => 'NOPE']), 'not valid');
            $this->assertSame('95.0000', $this->quote()->total->amount(), 'Without a code the best automatic one applies.');

            return Promotion::create(['name' => 'Spring', 'code' => 'SPRING', 'kind' => 'percent', 'value' => '20', 'starts_on' => '2020-01-01', 'usage_limit' => 1]);
        });
        $this->assertSame('80.0000', $this->book($this->tenant, $lahore, ['promo_code' => 'spring'])->total_amount);
        $this->assertRefused(fn () => $this->book($this->tenant, $lahore, ['promo_code' => 'SPRING']), 'not valid');
        $this->in($this->tenant, fn () => $this->assertSame(1, $promotion->refresh()->used));
    }

    public function test_a_distance_price_needs_positions(): void
    {
        $this->prices($this->tenant, [['weight_to' => null, 'amount' => '100']], [], ['per_km' => '2', 'free_km' => '10']);
        $this->in($this->tenant, function () {
            $this->assertSame('280.0000', $this->quote(km: '100')->total->amount());
            $this->assertSame('100.0000', $this->quote(km: '9.99')->total->amount());
            $this->expectException(NoRate::class);
            $this->quote();
        });
    }

    public function test_a_currency_needs_a_rate(): void
    {
        $this->prices($this->tenant, [['weight_to' => null, 'amount' => '1000']], []);
        $lahore = $this->branch($this->tenant, 'LHE');
        $this->assertRefused(fn () => $this->book($this->tenant, $lahore, ['currency' => 'USD']), 'no exchange rate for USD');
        $this->in($this->tenant, fn () => ExchangeRate::create(['base_currency' => 'PKR', 'currency' => 'USD', 'rate' => '280', 'effective_on' => '2020-01-01']));
        $s = $this->book($this->tenant, $lahore, ['currency' => 'USD', 'cod_amount' => '20']);
        $this->assertSame(['3.5700', 'USD', '20.0000'], [$s->total_amount, $s->currency, $s->cod_amount]);
        $this->assertSame('0.0035714286', (string) $s->exchange_rate);
    }

    /** @param  list<array<string, mixed>>  $rules */
    private function publish(array $rules, array $surcharges): RateCardVersion
    {
        $cards = app(RateCards::class);
        $draft = $cards->draft(RateCard::query()->first() ?? $cards->create('Standard prices', 'PKR'));
        $cards->save($draft, ['weight_step' => '0.500', 'rules' => $rules, 'surcharges' => $surcharges]);
        $cards->publish($draft, null, now('Asia/Karachi')->toDateString());

        return $draft;
    }

    private function quote(array $terms = [], ?int $merchant = null, string $to = 'Karachi', ?string $km = null, ?RateCardVersion $only = null): Quote
    {
        return app(Quoter::class)->quote(app(PriceBook::class), $this->standard(), new Route(['country' => 'PK', 'city' => 'Lahore'], ['country' => 'PK', 'city' => $to], $km), [['weight' => '1']], $terms, 'PKR', $merchant, $only);
    }

    private function standard(): ServiceType
    {
        return ServiceType::query()->where('code', 'STD')->firstOrFail();
    }

    private function assertRefused(callable $attempt, string $message): void
    {
        try {
            $attempt();
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }

        $this->fail("Expected a refusal: {$message}");
    }

    public function test_the_price_screens_from_a_new_list_to_a_booking(): void
    {
        $lahore = $this->branch($this->tenant, 'LHE');
        $owner = $this->owner($this->tenant);
        $this->signIn($this->tenant, $owner);
        $url = $this->url($this->tenant, '/app/prices');
        $this->call_('get', $url)->assertOk()->assertSee('Standard prices')->assertSee('Nothing published');
        $this->call_('post', "{$url}/areas", ['name' => 'North', 'places' => []])->assertSessionHasErrors('places');
        $this->call_('post', "{$url}/areas", ['name' => 'North', 'places' => [['country' => 'PK', 'city' => 'Gilgit', 'postal_prefix' => '']]])->assertSessionHas('status');
        $this->call_('post', "{$url}/taxes", ['name' => 'GST', 'percent' => '16', 'applies_to' => 'all'])->assertSessionHas('status');
        $this->call_('post', "{$url}/currencies", ['currency' => 'PKR', 'rate' => '2', 'effective_on' => '2020-01-01'])->assertSessionHasErrors('currency');
        $this->call_('post', "{$url}/currencies", ['currency' => 'USD', 'rate' => '280', 'effective_on' => '2020-01-01'])->assertSessionHas('status');
        $this->call_('post', "{$url}/promotions", ['name' => 'Spring', 'code' => 'spring', 'kind' => 'percent', 'value' => '10', 'starts_on' => '2020-01-01'])->assertSessionHas('status');

        [$card, $draft, $zone, $service] = $this->in($this->tenant, fn () => [$c = RateCard::query()->with('versions')->firstOrFail(), $c->draft(), PriceZone::query()->firstOrFail(), $this->standard()]);
        $rule = ['service' => $service->ulid, 'scope' => null, 'from_kind' => 'any', 'to_kind' => 'any', 'slabs' => [['weight_to' => null, 'amount' => '200']]];
        $body = ['weight_step' => '0.5', 'note' => null, 'rules' => [$rule, [...$rule, 'to_kind' => 'zone', 'to_zone' => $zone->ulid, 'slabs' => [['weight_to' => null, 'amount' => '500']]]], 'surcharges' => []];
        $save = fn (array $change) => $this->putJson("{$url}/versions/{$draft->ulid}", [...$body, ...$change]);
        $save(['rules' => [[...$rule, 'slabs' => [['weight_to' => null, 'amount' => 'x']]]]])->assertUnprocessable()->assertJsonValidationErrors('rules.0.slabs.0.amount');
        $save(['rules' => [[...$rule, 'slabs' => [['weight_to' => null, 'amount' => '1'], ['weight_to' => null, 'amount' => '2']]]]])->assertUnprocessable()->assertJsonPath('message', 'Price 1: only one row can be without an upper weight.');
        $save(['rules' => [[...$rule, 'to_kind' => 'city']]])->assertUnprocessable()->assertJsonPath('message', 'Price 1: name the place.');
        $save([])->assertOk();
        $this->call_('delete', "{$url}/areas/{$zone->ulid}")->assertSessionHas('error');
        $this->call_('get', "{$url}/versions/{$draft->ulid}")->assertOk()->assertSee('id="prices"', false);
        $this->call_('post', "{$url}/versions/{$draft->ulid}/publish", ['from' => now('Asia/Karachi')->toDateString()])->assertSessionHas('status');
        $save([])->assertUnprocessable();
        $this->call_('get', "{$url}/calculator?".http_build_query(['service' => $service->ulid, 'currency' => 'PKR', 'from_country' => 'PK', 'to_country' => 'PK', 'to_city' => 'gilgit', 'weight' => '2', 'code' => 'SPRING']))->assertOk()->assertSee('522.00')->assertSee('North');
        $this->book($this->tenant, $lahore);
        $this->call_('get', "{$url}/versions/{$draft->ulid}/try")->assertOk()->assertSee('232.00');

        foreach (['', '/areas', "/areas/{$zone->ulid}", '/areas/new', '/taxes', '/promotions', '/currencies', "/lists/{$card->ulid}", "/versions/{$draft->ulid}"] as $page) {
            $this->call_('get', $url.$page)->assertOk();
        }

        // Preparing and publishing are separate rights; a counter clerk has neither.
        $this->signIn($this->tenant, $this->staff($this->tenant, 'accountant'));
        $this->call_('post', "{$url}/lists/{$card->ulid}/draft")->assertRedirect();
        $new = $this->in($this->tenant, fn () => RateCardVersion::query()->where('status', 'draft')->firstOrFail());
        $this->call_('post', "{$url}/versions/{$new->ulid}/publish", ['from' => now()->addDay()->toDateString()])->assertForbidden();
        $this->signIn($this->tenant, $this->staff($this->tenant, 'booking_officer'));
        $this->call_('get', $url)->assertForbidden();
    }
}
