<?php

namespace Database\Seeders;

use App\Modules\Api\ApiKeys;
use App\Modules\Api\Models\WebhookEndpoint;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\AddressBook;
use App\Modules\Merchants\MerchantRequests;
use App\Modules\Merchants\MerchantTeam;
use App\Modules\Merchants\Models\Address;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\Booker;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentBooker;
use App\Modules\Shops\ShopOrders;
use App\Modules\Shops\Shops;
use App\Modules\Support\Tickets;
use App\Modules\Website\Models\Faq;
use App\Modules\Website\Models\Testimonial;
use App\Modules\Website\Models\WebsiteBanner;
use App\Modules\Website\Models\WebsiteMenu;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsiteSettings;
use App\Modules\Website\PageEditor;
use App\Modules\Website\Site;
use App\Modules\Website\SiteSettings;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Websites, portal accounts, customers and requests of the demo companies. The people and quotes are invented. */
class DemoWebsite
{
    private const PLACES = [
        'Lahore' => [31.5204, 74.3587], 'Rawalpindi' => [33.5651, 73.0169], 'Faisalabad' => [31.4504, 73.1350], 'Multan' => [30.1575, 71.5249], 'Karachi' => [24.8607, 67.0011],
        'Gdynia' => [54.5189, 18.5305], 'Poznan' => [52.4064, 16.9252], 'Krakow' => [50.0647, 19.9450], 'Alexandria' => [31.2001, 29.9187],
    ];

    /** The second language of a company, if it has one. */
    private const LANGUAGE = ['karakoram' => 'ur', 'delta-parcel' => 'ar'];

    public function __construct(
        private readonly TenantContext $context, private readonly SiteSettings $settings, private readonly PageEditor $pages, private readonly MerchantRequests $requests,
        private readonly AddressBook $book, private readonly ShipmentBooker $booker, private readonly MerchantTeam $team, private readonly DemoAdvanced $advanced,
    ) {}

    public function build(Tenant $tenant, Carbon $real): void
    {
        $this->context->run($tenant, function () use ($tenant, $real) {
            if (Branch::query()->doesntExist()) {
                return;
            }

            Carbon::setTestNow($real);
            app(Site::class)->forget();

            foreach (Branch::query()->get() as $branch) {
                [$branch->latitude, $branch->longitude] = self::PLACES[$branch->city];
                $branch->saveQuietly();
            }

            $this->settings->update(['contact' => ['phone' => Branch::query()->oldest('id')->value('phone'), 'hours' => 'Mon to Fri, 9:00 to 18:00', 'whatsapp' => null, 'email' => null, 'address' => null]]);

            foreach ([['We used to phone three people to find one parcel. Now the customer looks it up and we sell.', 'Ayesha Butt', 'Owner of a home goods shop'], ['The price on the website was the price I paid. That is all I ask.', 'Tomasz Lis', 'Sends spare parts every week'], ['Pickup at five, delivered the next noon. My mother had her medicine.', 'Salma Adel', 'Customer']] as $i => [$quote, $author, $role]) {
                Testimonial::create(['quote' => $quote, 'author' => $author, 'role' => $role, 'position' => $i + 1]);
            }

            WebsiteBanner::create(['heading' => 'Moving stock before the season?', 'text' => 'Book ten parcels or more in one go with a merchant account.', 'link_label' => 'See how it works', 'link' => 'page:ecommerce', 'position' => 1, 'locale' => 'en', 'starts_at' => $real->copy()->subDays(3)]);
            WebsiteBanner::create(['heading' => 'Holiday opening hours', 'text' => 'All branches close at 14:00 on the last day of the month.', 'position' => 2, 'locale' => 'en', 'starts_at' => $real->copy()->addDays(3), 'ends_at' => $real->copy()->addDays(9)]);

            foreach ([['Hira Sheikh', 'price', 'Can you give a price for forty boxes a month from our warehouse? About 8 kg each.', 5], ['Marek Krol', 'shipment', 'The receiver moved. Can the parcel go to the new address in the same city?', 28]] as [$name, $topic, $message, $hours]) {
                Carbon::setTestNow($real->copy()->subHours($hours));
                app(Tickets::class)->open(['name' => $name, 'email' => Str::slug($name, '.').'@example.com', 'topic' => $topic, 'subject' => Str::limit($message, 60), 'body' => $message, 'source' => 'website', 'locale' => 'en'], null);
                Carbon::setTestNow($real);
            }

            $this->portal($tenant);
            $this->customer($tenant);

            $this->advanced->lately($tenant, $real);

            if (isset(self::LANGUAGE[$tenant->slug])) {
                $this->translate(self::LANGUAGE[$tenant->slug]);
            }
        });
    }

    private function portal(Tenant $tenant): void
    {
        $merchant = Merchant::query()->where('business_name', 'Juniper Home')->firstOrFail();
        $roles = Role::query()->where('audience', 'merchant')->get()->keyBy('key');

        foreach ([['Nadia Rahman', 'merchant_admin'], ['Leo Hart', $roles->keys()->first(fn ($k) => $k !== 'merchant_admin')]] as [$name, $role]) {
            $user = User::create(['type' => UserType::Merchant, 'merchant_id' => $merchant->id, 'name' => $name, 'email' => Str::lower(Str::before($name, ' ')).'@juniper.example', 'locale' => 'en', 'password' => DemoSeeder::PASSWORD, 'email_verified_at' => now()]);
            $user->setRoles([$roles[$role]]);
        }

        $user = User::query()->where('email', 'nadia@juniper.example')->firstOrFail();
        $sender = BookingRules::senderFrom($merchant);
        $store = $this->book->save($user, null, [...$sender, 'label' => 'Main store', 'kind' => 'store', 'is_default' => true]);
        $this->book->save($user, null, [...$sender, 'label' => 'Warehouse', 'kind' => 'warehouse', 'line1' => '3 Depot Lane', 'is_default' => false]);

        foreach (Shipment::query()->where('merchant_id', $merchant->id)->latest('id')->limit(6)->get() as $s) {
            $this->book->remember($user, collect(Address::CONTACT)->mapWithKeys(fn ($k) => [$k => $s->getAttribute("receiver_{$k}")])->all());
        }

        $service = ServiceType::query()->where('code', 'STD')->firstOrFail();
        $receivers = Address::query()->ownedBy($user)->where('kind', Address::RECIPIENT)->limit(3)->get();
        $booked = $receivers->map(fn (Address $a, int $i) => $this->booker->book([
            'service' => $service->ulid, 'payment_method' => 'account', 'order_ref' => 'JH-'.(3101 + $i), 'sender' => $store->contact(), 'address_id' => $store->id, 'receiver' => $a->contact(), 'pieces' => [['weight' => '1.5', 'contents' => 'Cushions']],
        ], $user, 'portal', (string) Str::uuid()));
        $this->requests->ask($user, 'pickup', $booked->take(2)->pluck('ulid')->all(), ['address' => $store->ulid, 'wanted_date' => now($tenant->timezone)->addDay()->toDateString(), 'wanted_window' => Shipment::PICKUP_WINDOWS[0], 'reason' => 'Ring at the side door.']);
        $this->requests->ask($user, 'cancellation', [$booked->last()->ulid], ['reason' => 'The customer ordered twice.']);

        app(Shops::class)->allowed() && $this->programs($user, $merchant, $receivers->first());

        // Someone who applied on the website and waits for an answer.
        $this->team->register(['business_name' => 'Marigold Crafts', 'contact_name' => 'Iris Okoye', 'phone' => $merchant->phone, 'line1' => '8 Kiln Street', 'line2' => null, 'city' => $merchant->city, 'state' => null, 'postal_code' => $merchant->postal_code, 'country' => $merchant->country, 'tax_number' => 'TX-448120', 'monthly_volume' => '51-300', 'website' => 'https://marigold.example'], 'iris@marigold.example', 'en');
        User::query()->where('email', 'iris@marigold.example')->firstOrFail()->forceFill(['password' => DemoSeeder::PASSWORD, 'email_verified_at' => now()])->save();
    }

    /** A website of the merchant that sends orders, and what belongs to it. The keys of a demo are nobody's: nothing shows them again. */
    private function programs(User $user, Merchant $merchant, Address $to): void
    {
        app(ApiKeys::class)->create($user, $merchant, 'Web shop', ['orders.write', 'shipments.read', 'webhooks.manage'], null);
        WebhookEndpoint::create(['merchant_id' => $merchant->id, 'url' => 'https://shop.juniper.example/courier', 'events' => ['shipment.status_changed'], 'secret' => Str::random(40), 'is_active' => false, 'failing_since' => now()->subDays(3), 'created_by' => $user->id]);
        $shop = app(Shops::class)->add($user, $merchant, 'custom', 'juniper.example', null, [], ['book' => 'manual', 'service' => 'STD', 'weight' => '1']);
        $orders = app(ShopOrders::class);
        $currency = $user->tenant->currency;

        foreach ([['7411', 'Linen cushion', 2, '0'], ['7412', 'Oak tray', 1, '1450'], ['7413', 'Table lamp', 1, '3200'], ['7414', 'Wool throw', 1, '0']] as $i => [$id, $item, $count, $cod]) {
            $receiver = [...array_intersect_key($to->contact(), array_flip(Address::CONTACT)), ...($i === 1 ? ['phone' => null] : [])];
            $order = $orders->take($shop, ['external_id' => $id, 'number' => "#{$id}", 'status' => 'open', 'ordered_at' => now()->subHours(5 - $i)->toIso8601String(), 'currency' => $currency, 'total' => $cod === '0' ? '900' : $cod, 'due' => $cod, 'method' => $cod === '0' ? '' : 'cod', 'paid' => $cod === '0', 'cancelled' => false, 'weight' => '1.2', 'note' => null, 'items' => [['name' => $item, 'quantity' => $count]], 'receiver' => $receiver]);
            $i < 2 && $order ? $orders->book($order) : null;
        }
    }

    private function customer(Tenant $tenant): void
    {
        $user = User::create(['type' => UserType::Customer, 'name' => 'Omid Sattar', 'email' => 'omid@example.com', 'phone' => '+000 555 0177', 'locale' => 'en', 'password' => DemoSeeder::PASSWORD, 'email_verified_at' => now()]);
        $branches = Branch::query()->oldest('id')->get();
        $person = fn (string $name, Branch $at) => ['name' => $name, 'company' => null, 'phone' => '+000 555 0177', 'email' => null, 'line1' => '22 Orchard Row', 'line2' => null, 'city' => $at->city, 'state' => null, 'postal_code' => $at->postal_code, 'country' => $tenant->country];
        $home = $this->book->save($user, null, [...$person('Omid Sattar', $branches->first()), 'label' => 'Home', 'kind' => 'pickup', 'is_default' => true]);
        $this->book->remember($user, $person('Rosa Lindgren', $branches->last()));
        $this->booker->book(['service' => ServiceType::query()->where('code', 'STD')->value('ulid'), 'payment_method' => 'sender_cash', 'sender' => $home->contact(), 'address_id' => $home->id, 'receiver' => $person('Rosa Lindgren', $branches->last()), 'pieces' => [['weight' => '0.8', 'contents' => 'Gift']]], Booker::of($user), 'website', (string) Str::uuid());
    }

    private function translate(string $locale): void
    {
        $this->settings->addLanguage($locale);
        $words = require __DIR__."/demo-site-{$locale}.php";
        $settings = WebsiteSettings::query()->firstOrFail();
        $settings->update(['texts' => [...$settings->texts, $locale => $words['texts']]]);

        foreach ($words['pages'] as $kind => $page) {
            $row = WebsitePage::query()->where('locale', $locale)->where('kind', $kind)->with('sections')->firstOrFail();
            $row->update([...array_diff_key($page, ['sections' => true]), 'status' => 'published']);

            if (isset($page['sections'])) {
                $this->pages->write($row, array_map(fn ($s) => ['type' => $s[0], 'is_visible' => true, 'content' => $s[1]], $page['sections']));
            } elseif ($kind !== 'faq') {
                $this->pages->write($row, []);
            }
        }

        foreach ($words['menus'] as $place => $items) {
            WebsiteMenu::create(['place' => $place, 'locale' => $locale, 'items' => array_map(fn ($i) => ['label' => $i[0], 'link' => $i[1] ? "page:{$i[1]}" : null, 'children' => array_map(fn ($c) => ['label' => $c[0], 'link' => "page:{$c[1]}"], $i[2] ?? [])], $items)]);
        }

        foreach ($words['faqs'] as $i => [$topic, $question, $answer]) {
            Faq::create(['locale' => $locale, 'position' => $i + 1, 'topic' => $topic, 'question' => $question, 'answer' => "<p>{$answer}</p>"]);
        }
    }
}
