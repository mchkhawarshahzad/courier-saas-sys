<?php

namespace Tests\Feature;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\PermissionCatalogue;
use App\Modules\Merchants\MerchantRequests;
use App\Modules\Merchants\Models\Address;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\MerchantDocument;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Shipments\Models\ParcelCategory;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentStatus;
use App\Modules\Website\SiteSettings;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Operations;
use Tests\TestCase;

/** Everything a visitor, a customer or a merchant can read exists in every language the website offers. */
class TranslationTest extends TestCase
{
    use Operations, RefreshDatabase;

    /** Screens and messages of these people. The staff panel is in English. */
    private const PLACES = [
        'resources/views/site', 'resources/views/portal', 'resources/views/account', 'resources/views/auth', 'resources/views/tenant/imports', 'resources/views/tenant/reports', 'resources/views/errors',
        'resources/views/tenant/shipments/print-labels.blade.php', 'resources/views/tenant/shipments/print-airway-bills.blade.php',
        'resources/views/components/layouts', 'resources/views/components/field.blade.php', 'resources/views/components/network-map.blade.php',
        'app/Modules/Merchants/Http/Portal', 'app/Modules/Merchants/Notifications', 'app/Modules/Merchants/AddressBook.php', 'app/Modules/Merchants/MerchantDocuments.php', 'app/Modules/Merchants/MerchantRequests.php', 'app/Modules/Merchants/MerchantTeam.php',
        'app/Modules/Website/Notifications', 'app/Modules/Website/Http/ContactController.php', 'app/Modules/Website/Http/QuoteController.php', 'app/Modules/Website/Http/RegistrationController.php',
        'app/Modules/Identity/Http/PasswordController.php', 'app/Modules/Identity/Http/ProfileController.php', 'app/Modules/Identity/Http/SignInController.php', 'app/Modules/Identity/Notifications/PasswordResetLink.php',
        'app/Modules/Pricing/Quoter.php', 'app/Modules/Reports', 'app/Modules/Shipments/Import', 'app/Modules/Shipments/BookingRules.php', 'app/Modules/Shipments/ShipmentBooker.php', 'app/Modules/Shipments/StatusMachine.php',
        'app/Modules/Shipments/Http/BookingForm.php', 'app/Modules/Shipments/Http/ImportController.php', 'app/Modules/Shipments/Http/TrackingController.php', 'app/Core/Mail',
    ];

    /** @return array<string, array{string}> */
    public static function languages(): array
    {
        return ['Arabic' => ['ar'], 'Urdu' => ['ur']];
    }

    #[DataProvider('languages')]
    public function test_texts_in_the_code_are_translated(string $locale): void
    {
        $known = json_decode(File::get(lang_path("{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
        $keys = [...self::keysIn(self::PLACES), ...self::scriptKeys()];

        $this->assertSame([], array_values(array_unique(array_filter($keys, fn ($key) => ! isset($known[$key])))));

        // Names and numbers put into a text must survive the translation.
        foreach ($known as $key => $text) {
            preg_match_all('/:[a-z_]+/', $key, $wanted);
            preg_match_all('/:[a-z_]+/', $text, $found);
            $this->assertSame([], array_diff($wanted[0], $found[0]), $key);
        }
    }

    public function test_scripts_get_exactly_the_texts_they_use(): void
    {
        $listed = json_decode(File::get(lang_path('scripts.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertEqualsCanonicalizing(self::scriptKeys(), $listed);
    }

    #[DataProvider('languages')]
    public function test_validation_messages_are_translated(string $locale): void
    {
        foreach (['validation', 'pagination', 'passwords', 'auth'] as $file) {
            $english = is_file(lang_path("en/{$file}.php")) ? require lang_path("en/{$file}.php") : require base_path("vendor/laravel/framework/src/Illuminate/Translation/lang/en/{$file}.php");
            $english = array_diff_key($english, ['custom' => 1, 'attributes' => 1]);
            $this->assertSame([], array_diff(array_keys(array_filter(\Arr::dot($english))), array_keys(\Arr::dot(require lang_path("{$locale}/{$file}.php")))), $file);
        }
    }

    #[DataProvider('languages')]
    public function test_every_screen_is_translated(string $locale): void
    {
        $this->platformReady();
        $tenant = $this->tenant();
        $origin = $this->branch($tenant, 'LHE');
        $to = $this->branch($tenant, 'KHI', 'Karachi');
        $this->rates($tenant);
        $missing = [];
        Lang::handleMissingKeysUsing(function (string $key, array $replace, string $asked) use (&$missing) {
            if ($asked !== 'en') {
                $missing[$key] = true;
            }

            return $key;
        });

        // What a new company starts with; its own words are its own.
        $this->in($tenant, function () use ($locale) {
            app(SiteSettings::class)->addLanguage($locale);
            app()->setLocale($locale);
            collect([ShipmentStatus::query()->pluck('label'), ServiceType::query()->pluck('name'), ParcelCategory::query()->pluck('name'), Role::query()->where('audience', 'merchant')->pluck('name'),
                array_column(PermissionCatalogue::portalModules()['Merchant portal'], 'label'), array_values(Address::PLACES), Shipment::PAYMENT, ['Fuel surcharge', 'Insurance', 'Cash on delivery fee', 'Discount'], Merchant::VOLUMES, MerchantDocument::TYPES,
                array_column(MerchantDocument::STATES, 0), array_column(ShipmentRequest::KINDS, 0), array_column(ShipmentRequest::STATES, 0)])->flatten()->each(fn ($text) => __($text));
            app()->setLocale('en');
        });

        foreach (['/', '/track?n=TRK1,NOPE', '/book', '/rates?from_country=PK&from_city=Lahore&to_country=PK&to_city=Karachi&weight=2', '/branches', '/contact', '/faq', '/merchants', '/customer-login', '/merchant-login'] as $path) {
            // The words of a page are drafts in a new language; its tools are not.
            $this->call_('get', $this->url($tenant, "/{$locale}{$path}"));
        }

        $merchant = $this->merchant($tenant, ['billing_type' => 'account']);
        $user = $this->portalUser($tenant, $merchant);
        $customer = $this->customer($tenant);
        $this->in($tenant, fn () => collect([$user, $customer])->each->update(['locale' => $locale]));
        $shipment = $this->book($tenant, $origin, ['merchant' => $merchant->ulid, 'payment_method' => 'account']);
        $done = $this->deliver($tenant, $this->book($tenant, $origin, ['merchant' => $merchant->ulid, 'payment_method' => 'account']), $origin, $to);
        $this->in($tenant, fn () => app(MerchantRequests::class)->ask($user, 'cancellation', [$shipment->ulid], ['reason' => 'x']));

        $this->visit($tenant, $user, ['/merchant', '/merchant/shipments', "/merchant/shipments/{$shipment->ulid}", "/merchant/shipments/{$done->ulid}", "/merchant/shipments/print/labels?s[]={$done->ulid}", "/merchant/shipments/print/airway-bills?s[]={$done->ulid}", '/merchant/book', '/merchant/bulk', '/merchant/imports',
            '/merchant/places', '/merchant/places/new', '/merchant/recipients', '/merchant/recipients/new', '/merchant/requests', '/merchant/requests/new/pickup', "/merchant/requests/new/cancellation?s={$shipment->ulid}", '/merchant/business', '/merchant/team', '/merchant/profile',
            '/merchant/reports', '/merchant/reports/booking', '/merchant/reports/delivery', '/merchant/reports/undelivered', '/merchant/reports/ageing', '/merchant/reports/delayed']);
        $this->visit($tenant, $customer, ['/account', '/account/places', '/account/places/new', '/account/recipients', '/account/profile']);

        $this->assertSame([], array_keys($missing));
    }

    private function visit(Tenant $tenant, $user, array $paths): void
    {
        $this->signIn($tenant, $user);

        foreach ($paths as $path) {
            $this->call_('get', $this->url($tenant, $path))->assertOk();
        }
    }

    /** @return list<string> */
    private static function scriptKeys(): array
    {
        $keys = [];

        foreach ([resource_path('js/site.js'), resource_path('js/booking.js'), resource_path('js/branch-map.js'), ...glob(resource_path('js/booking/*.vue'))] as $file) {
            preg_match_all('/\bt\(\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"([^"]*)")/', File::get($file), $m, PREG_SET_ORDER);
            $keys = [...$keys, ...array_map(fn ($x) => stripslashes(end($x)), $m)];
        }

        return array_values(array_unique([...$keys, 'Name', 'Phone', 'Address', 'City', 'Postcode', 'Country', 'Weight, kg', 'Contents', 'Cash on delivery', 'Order reference']));
    }

    /**
     * @param  list<string>  $places
     * @return list<string>
     */
    private static function keysIn(array $places): array
    {
        $keys = [];

        foreach ($places as $place) {
            foreach (is_file(base_path($place)) ? [base_path($place)] : (is_dir(base_path($place)) ? File::allFiles(base_path($place)) : []) as $file) {
                $code = File::get((string) $file);
                preg_match_all('/(?:__|trans_choice)\(\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"([^"$]*)")/', $code, $calls, PREG_SET_ORDER);
                preg_match_all('/<x-(?:field|switch)\b(?:[^>"]|"[^"]*")*>/', $code, $tags);
                preg_match_all('/(?<![:\w-])(?:label|hint|placeholder-option)="([^"{]+)"/', implode('', $tags[0]), $labels);
                $keys = [...$keys, ...array_map(fn ($x) => stripslashes(end($x)), $calls), ...$labels[1]];
            }
        }

        return array_values(array_filter(array_unique($keys), fn ($key) => preg_match('/[a-z]/i', $key)));
    }
}
