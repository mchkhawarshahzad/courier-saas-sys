<?php

namespace Database\Seeders;

use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\Handovers;
use App\Modules\Carriers\Models\CarrierAccount;
use App\Modules\Customs\Customs;
use App\Modules\Customs\Models\DutyRate;
use App\Modules\Customs\Models\RestrictedCommodity;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Routes;
use App\Modules\Hub\ScanDesk;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Partners;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentBooker;
use App\Modules\Sla\Models\SlaPolicy;
use App\Modules\Sla\Slas;
use App\Modules\Support\Claims;
use App\Modules\Support\Models\ClosedDay;
use App\Modules\Support\Models\SupportSettings;
use App\Modules\Support\Tickets;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Franchises, promises, customs, a local carrier, tickets and claims of a demo company, made with the classes behind the screens. */
class DemoAdvanced
{
    /**
     * What has to be agreed before the first parcel.
     *
     * @param  list<Branch>  $branches
     * @param  Collection<string, ServiceType>  $services  by code
     */
    public function agree(Tenant $tenant, User $owner, array $branches, Collection $services, float $factor): void
    {
        SupportSettings::current()->update(['working_hours' => [...array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat'], ['09:00', '18:00']), 'sun' => null]]);
        ClosedDay::create(['day' => now()->addDays(45)->toDateString(), 'name' => 'Stocktaking']);

        foreach ([['Standard delivery', 'delivery', 'received', 72, null], ['Express delivery', 'delivery', 'booking', 48, 'EXP'], ['First attempt', 'attempt', 'received', 48, null]] as [$name, $kind, $starts, $hours, $service]) {
            SlaPolicy::create(['name' => $name, 'kind' => $kind, 'starts' => $starts, 'hours' => $hours, 'service_type_id' => $service ? $services[$service]->id : null, 'skip_holds' => true, 'skip_closed_days' => true, 'is_active' => true]);
        }

        // One of the smaller branches belongs to somebody else.
        if (isset($branches[2])) {
            $partner = app(Partners::class)->save(new Partner(['kind' => 'franchise']), ['code' => 'FR-'.$branches[2]->code, 'name' => "{$branches[2]->city} Franchise", 'contact_name' => 'Nasir Qureshi', 'email' => 'franchise@example.com', 'is_active' => true], [$branches[2]->ulid]);
            app(Partners::class)->agree($owner, $partner, ['number' => 'FA-01', 'starts_on' => now()->subYear()->toDateString(), 'ends_on' => null, 'note' => null], [
                ['service_type_id' => null, 'event' => 'booking', 'type' => 'percent', 'value' => '10'], ['service_type_id' => null, 'event' => 'delivery', 'type' => 'fixed', 'value' => (string) (0.75 * $factor)], ['service_type_id' => $services['EXP']->id, 'event' => 'delivery', 'type' => 'fixed', 'value' => (string) (1.5 * $factor)],
            ], null);
        }
    }

    /** What happened lately, seen from now. */
    public function lately(Tenant $tenant, Carbon $real): void
    {
        $owner = User::query()->oldest('id')->firstOrFail();
        $staff = fn (string $name) => User::query()->where('name', $name)->firstOrFail();
        $nadia = User::query()->where('email', 'nadia@juniper.example')->firstOrFail();
        $merchant = Merchant::query()->where('business_name', 'Juniper Home')->firstOrFail();
        $of = fn () => Shipment::query()->where('merchant_id', $merchant->id)->where('source', '!=', 'return');
        $done = $of()->where('category', StatusCategory::Delivered)->latest('delivered_at')->limit(4)->get();
        $before = fn (int $hours) => Carbon::setTestNow($real->copy()->subHours($hours));

        if (count($done) === 4) {
            $say = function (int $hours, Shipment $s, string $topic, string $subject, string $body) use ($before, $nadia) {
                $before($hours);

                return app(Tickets::class)->open(['topic' => $topic, 'subject' => $subject, 'body' => $body, 'source' => 'portal'], $nadia, $s);
            };
            // Paid, decided and still open.
            foreach ([[150, 'damage', '1800', 'Lamp arrived broken', 'The glass of the lamp was in pieces. The box had a hole at one corner.'], [50, 'loss', '950', 'One cushion missing', 'Three cushions were sent and the customer found two.'], [6, 'damage', '2400', 'Scratched table top', 'A long scratch across the top. The customer wants the money back.']] as $i => [$hours, $kind, $amount, $subject, $body]) {
                $amount = (string) round((float) $amount * ($tenant->currency === 'PKR' ? 1 : 0.05), 2);
                $ticket = $say($hours, $done[$i], 'shipment', $subject, $body);
                $claim = app(Claims::class)->submit($ticket, $nadia, $kind, $amount, $body);

                if ($i < 2) {
                    $before($hours - 5);
                    app(Tickets::class)->staffAnswers($ticket, $staff('Sara Malik'), 'We are sorry. We have looked at the photos of the hand-over and accept part of the claim.', [], 'waiting');
                    $limit = app(Claims::class)->limit($claim);
                    $accept = (string) round(min((float) $amount * 0.8, $limit ? (float) $limit->amount() : INF), 2);
                    (float) $accept > 0 ? app(Claims::class)->approve($claim, $staff('Sara Malik'), $accept, 'Packing was not suitable for glass.') : app(Claims::class)->decline($claim, $staff('Sara Malik'), 'Nothing is left to pay for this parcel.');
                }

                if ($i === 0 && $claim->refresh()->state === 'approved') {
                    $before($hours - 20);
                    app(Claims::class)->pay($claim, $staff('Lin Chen'), null, null, null, (string) Str::uuid());
                    app(Tickets::class)->move($ticket->refresh(), $staff('Sara Malik'), 'solved');
                }
            }

            $ticket = $say(3, $done[3], 'complaint', 'Rider did not ring', 'The rider left the parcel with a neighbour without ringing. Please talk to him.');
            app(Tickets::class)->note($ticket, $staff('Sara Malik'), 'Omar, please ask the rider what happened.', []);
            app(Tickets::class)->assign($ticket, $staff('Sara Malik'), $staff('Omar Haddad'));
        }

        // A local company takes parcels to places where no branch is.
        $account = CarrierAccount::create(['carrier' => 'manual', 'name' => 'Mountain Link', 'credentials' => [], 'is_active' => true, 'partner_id' => Partner::create(['kind' => 'delivery', 'code' => 'MTL', 'name' => 'Mountain Link', 'phone' => $owner->phone])->id]);
        $waiting = Shipment::query()->with('location', 'origin')->where('category', StatusCategory::Facility)->orderByDesc('id')->limit(30)->get()->filter(fn (Shipment $s) => app(Handovers::class)->obstacle($s, $owner) === null)->take(2)->values();

        foreach ($waiting as $i => $s) {
            $before(4);
            $h = app(Handovers::class)->book($owner, $s, $account, ['number' => 'ML-'.(70412 + $i), 'price' => $tenant->currency === 'PKR' ? '420' : '21', 'currency' => $tenant->currency]);

            if ($i === 0) {
                $before(3);
                app(Handovers::class)->leave($owner, $h);
                $before(1);
                app(Handovers::class)->typed($owner, $h->refresh(), 'moving', 'Reached their depot', now()->toIso8601String(), null, null);
            }
        }

        Carbon::setTestNow($real);

        if (app(Customs::class)->allowed()) {
            $this->abroad($tenant, $owner, $merchant);
        }

        app(Slas::class)->watch();
        Run::query()->where('status', '!=', 'finished')->get()->each(fn (Run $run) => app(Routes::class)->plan($run));
    }

    /** Two parcels for another country: one may leave, one waits for its papers. */
    private function abroad(Tenant $tenant, User $owner, Merchant $merchant): void
    {
        $to = $tenant->country === 'AE' ? 'PK' : 'AE';
        DutyRate::create(['country' => $to, 'hs_prefix' => '', 'duty_percent' => '5', 'tax_percent' => '5', 'allowance' => '0', 'on_freight' => true]);
        DutyRate::create(['country' => $to, 'hs_prefix' => '4901', 'duty_percent' => '0', 'tax_percent' => '0', 'allowance' => '0', 'on_freight' => false]);
        RestrictedCommodity::create(['country' => null, 'word' => 'fireworks', 'note' => 'Explosive. No vehicle may carry them.']);
        RestrictedCommodity::create(['country' => $to, 'word' => 'medicine*', 'document' => 'Permit of the health ministry', 'note' => 'Prescription medicines need a permit.']);
        $branch = Branch::query()->oldest('id')->firstOrFail();
        $express = ServiceType::query()->where('code', 'EXP')->firstOrFail();

        foreach ([['Layla Haddad', true], ['Omar Nasser', false]] as [$name, $papers]) {
            $s = app(ShipmentBooker::class)->book([
                'merchant' => $merchant->ulid, 'service' => $express->ulid, 'origin_branch' => $branch->ulid, 'payment_method' => 'account', 'sender' => BookingRules::senderFrom($merchant),
                'receiver' => ['name' => $name, 'phone' => '+971 50 5550'.($papers ? '142' : '177'), 'email' => Str::slug($name, '.').'@example.com', 'line1' => 'Al Wasl Road 12', 'city' => 'Dubai', 'country' => $to], 'pieces' => [['weight' => '2.4', 'contents' => 'Cushion covers']],
                'customs' => $papers ? ['incoterm' => 'DAP', 'reason' => 'sale', 'currency' => $tenant->currency, 'items' => [
                    ['description' => 'Cotton cushion covers', 'hs_code' => '6304.92', 'origin' => $tenant->country, 'quantity' => 6, 'weight' => '1.6', 'unit_value' => '850'], ['description' => 'Printed catalogue', 'hs_code' => '4901.99', 'origin' => $tenant->country, 'quantity' => 1, 'weight' => '0.4', 'unit_value' => '300'],
                ]] : null,
            ], $owner, 'panel', (string) Str::uuid());

            foreach ($s->pieces()->pluck('barcode') as $code) {
                app(ScanDesk::class)->receive($owner, $branch, $code, (string) Str::uuid());
            }
        }
    }
}
