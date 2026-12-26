<?php

namespace Tests\Feature;

use App\Modules\Api\Models\ApiKey;
use App\Modules\Api\Models\WebhookDelivery;
use App\Modules\Api\Webhooks;
use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\CarrierProgress;
use App\Modules\Customs\Models\CustomsDeclaration;
use App\Modules\Dispatch\Models\DeliveryAttempt;
use App\Modules\Dispatch\Models\ProofOfDelivery;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Finance\Http\InvoiceController;
use App\Modules\Finance\Invoicing;
use App\Modules\Finance\Models\CashDifference;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\MerchantBankAccount;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Finance\Payouts;
use App\Modules\Finance\Settlements;
use App\Modules\Finance\Statement;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\PermissionCatalogue;
use App\Modules\Merchants\MerchantRequests;
use App\Modules\Merchants\Models\Address;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\MerchantDocument;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Messaging\EventCatalogue;
use App\Modules\Messaging\Models\Happening;
use App\Modules\Messaging\Models\Message;
use App\Modules\Pricing\Models\RateSurcharge;
use App\Modules\Returns\Models\ShipmentReturn;
use App\Modules\Returns\Returns;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Models\ParcelCategory;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentStatus;
use App\Modules\Shops\Models\IntegrationOrder;
use App\Modules\Shops\ShopCatalogue;
use App\Modules\Shops\Shops;
use App\Modules\Support\Claims;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Tickets;
use App\Modules\Website\SiteSettings;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Finance;
use Tests\TestCase;

/** Everything a visitor, a customer or a merchant can read exists in every language the website offers. */
class TranslationTest extends TestCase
{
    use Finance, RefreshDatabase;

    /** Screens and messages of these people. The staff panel is in English. */
    private const PLACES = [
        'resources/views/site', 'resources/views/portal', 'resources/views/account', 'resources/views/rider', 'resources/views/auth', 'resources/views/tenant/imports', 'resources/views/tenant/reports', 'resources/views/errors',
        'resources/views/tenant/shipments/print-labels.blade.php', 'resources/views/tenant/shipments/print-airway-bills.blade.php',
        'resources/views/components/layouts', 'resources/views/components/field.blade.php', 'resources/views/components/network-map.blade.php', 'resources/views/components/scan.blade.php', 'resources/views/components/hand-over.blade.php', 'resources/views/components/proof.blade.php', 'resources/views/components/stop-work.blade.php', 'resources/views/components/stop-place.blade.php',
        'resources/views/tenant/merchants/_statement.blade.php', 'resources/views/tenant/settlements/_items.blade.php', 'resources/views/tenant/settlements/pdf.blade.php', 'resources/views/tenant/invoices/_document.blade.php', 'resources/views/tenant/invoices/pdf.blade.php', 'resources/views/tenant/invoices/receipt.blade.php', 'resources/views/tenant/prices/_prices.blade.php',
        'app/Modules/Finance/Http/PortalFinanceController.php', 'app/Modules/Finance/Statement.php', 'app/Modules/Finance/ShipmentMoney.php', 'app/Modules/Finance/Credit.php',
        'resources/views/tenant/shipments/proof-pdf.blade.php', 'app/Modules/Dispatch', 'app/Modules/Riders/RiderManager.php', 'app/Modules/Riders/Notifications', 'app/Modules/RiderApp', 'app/Modules/Returns/Http/ReturnController.php', 'app/Modules/Returns/Returns.php',
        'app/Modules/Merchants/Http/Portal', 'app/Modules/Merchants/Notifications', 'app/Modules/Merchants/AddressBook.php', 'app/Modules/Merchants/MerchantDocuments.php', 'app/Modules/Merchants/MerchantRequests.php', 'app/Modules/Merchants/MerchantTeam.php',
        'app/Modules/Website/Notifications', 'app/Modules/Website/Http/ContactController.php', 'app/Modules/Website/Http/QuoteController.php', 'app/Modules/Website/Http/RegistrationController.php',
        'app/Modules/Identity/Http/PasswordController.php', 'app/Modules/Identity/Http/ProfileController.php', 'app/Modules/Identity/Http/SignInController.php', 'app/Modules/Identity/Notifications/PasswordResetLink.php',
        'app/Modules/Pricing/Quoter.php', 'app/Modules/Reports', 'app/Modules/Shipments/Import', 'app/Modules/Shipments/BookingRules.php', 'app/Modules/Shipments/ShipmentBooker.php', 'app/Modules/Shipments/StatusMachine.php',
        'app/Modules/Shipments/Http/BookingForm.php', 'app/Modules/Shipments/Http/ImportController.php', 'app/Modules/Shipments/Http/TrackingController.php', 'app/Core/Mail',
        'resources/views/tenant/carriers/_way.blade.php', 'resources/views/customs', 'app/Modules/Customs/Customs.php', 'app/Modules/Customs/CustomsRules.php', 'app/Modules/Customs/Http/CustomsController.php', 'app/Modules/Customs/Models',
        'app/Modules/Shops', 'app/Modules/Api/Webhooks.php', 'app/Modules/Api/ApiKeys.php', 'app/Modules/Api/Http/PortalApiController.php', 'app/Modules/Api/Http/DocsController.php', 'app/Modules/Api/Notifications', 'app/Modules/Messaging/Http/InboxController.php', 'app/Modules/Messaging/Http/HookController.php', 'app/Core/Http/PublicAddress.php',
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
        $keys = [...self::keysIn(self::PLACES), ...self::scriptKeys(), ...array_column(CarrierProgress::GROUPS, 1)];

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
                array_column(PermissionCatalogue::portalModules()['Merchant portal'], 'label'), array_values(Address::PLACES), CustomsDeclaration::INCOTERMS, CustomsDeclaration::REASONS, Shipment::PAYMENT, ['Fuel surcharge', 'Insurance', 'Cash on delivery fee', 'Discount'], Merchant::VOLUMES, MerchantDocument::TYPES,
                array_column(MerchantDocument::STATES, 0), array_column(ShipmentRequest::KINDS, 0), array_column(ShipmentRequest::STATES, 0),
                array_column([...Run::STATES, ...RunStop::STATES, ...ShipmentReturn::STATES, ...ShipmentReturn::ANSWERS, ...Rider::AVAILABILITY], 0), RunStop::KINDS, ShipmentReturn::KINDS, ShipmentReturn::REASONS, ProofOfDelivery::RELATIONS, array_map(fn ($r) => array_column($r, 0), DeliveryAttempt::REASONS),
                ApiKey::SCOPES, Happening::KINDS, EventCatalogue::CHANNELS, array_column([...Message::STATES, ...WebhookDelivery::STATES, ...IntegrationOrder::STATES, ...IntegrationOrder::TOLD], 0),
                array_map(fn ($e) => [$e['label'], array_map(fn ($to) => [$to['subject'] ?? [], $to['body'] ?? [], $to['short'] ?? []], $e['to'])], EventCatalogue::all()),
                array_map(fn ($a) => [$a::LABEL, $a::STEPS, array_map(fn ($f) => [$f[0], $f[3] ?? []], $a::FIELDS)], ShopCatalogue::ALL), Statement::TEXTS, Invoice::KINDS, InvoiceController::STATES, Payment::METHODS, RateSurcharge::BASES, array_column([...Settlement::STATES, ...MerchantBankAccount::STATES, ...array_values(CashDifference::STATES)], 0), ['Credited', 'Paid', 'Overdue', 'Open', 'Partly paid']])->flatten()->each(fn ($text) => __($text));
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
        $shop = $this->in($tenant, fn () => app(Shops::class)->add($user, $merchant, 'opencart', 'x', 'https://93.184.216.34', [], ['book' => 'manual', 'service' => 'STD']));
        $order = $this->in($tenant, fn () => IntegrationOrder::create(['integration_id' => $shop->id, 'external_id' => '1', 'number' => '1', 'state' => 'waiting', 'ordered_at' => now(), 'data' => ['currency' => 'PKR', 'due' => '5', 'total' => '5', 'method' => 'cod.cod', 'weight' => null, 'items' => [], 'receiver' => []]]));
        $endpoint = $this->in($tenant, fn () => app(Webhooks::class)->subscribe($user, $merchant, 'https://93.184.216.34/x', ['shipment.booked']));
        $page = "/merchant/shops/{$shop->ulid}";
        $this->visit($tenant, $user, ['/merchant/shops', ...array_map(fn ($p) => "/merchant/shops?add={$p}", array_keys(ShopCatalogue::ALL)), $page, "{$page}/settings", "{$page}/log", "{$page}/orders/{$order->ulid}", '/merchant/api', '/merchant/api/log', "/merchant/api/webhooks/{$endpoint->ulid}", '/merchant/messages', '/merchant/messages/settings']);
        // A rider in the middle of a run, and a return that has come back.
        $rider = $this->rider($tenant, $origin);
        $this->in($tenant, fn () => $rider->user->update(['locale' => $locale]));
        [$first, $second, $back] = [$this->ready($tenant, $origin, ['merchant' => $merchant->ulid, 'payment_method' => 'account']), $this->ready($tenant, $origin), $this->ready($tenant, $origin, ['merchant' => $merchant->ulid, 'payment_method' => 'account'])];
        $pickup = $this->book($tenant, $origin, ['pickup_date' => now('Asia/Karachi')->toDateString()]);
        $run = $this->sendOut($tenant, $rider, $first, $second);
        $this->assignTo($tenant, $rider, $pickup);
        $this->handOver($tenant, $first);
        $this->in($tenant, function () use ($tenant, $back) {
            $return = app(Returns::class)->ask($this->owner($tenant), $back->refresh(), ['kind' => 'origin', 'reason' => 'merchant']);
            app(Returns::class)->handOver($this->owner($tenant), $return, ['operation_id' => (string) Str::uuid(), 'recipient' => 'Sender']);
        });
        $this->money($tenant, $origin, $rider, $merchant, $user);
        $this->visit($tenant, $rider->user, ['/rider/cash', '/rider', "/rider/runs/{$run->ulid}", ...array_map(fn ($s) => '/rider/stops/'.$this->stopOf($tenant, $s)->ulid, [$first, $second, $pickup]), '/rider/history', '/rider/profile']);
        $this->visit($tenant, $user, ['/merchant/returns', '/merchant/reports/returns', '/merchant/reports/success', "/merchant/shipments/{$first->ulid}"]);
        $this->visit($tenant, $customer, ['/account', '/account/places', '/account/places/new', '/account/recipients', '/account/profile']);

        $ticket = $this->in($tenant, function () use ($tenant, $user, $first) {
            $ticket = app(Tickets::class)->open(['topic' => 'complaint', 'subject' => 'x', 'body' => 'x', 'source' => 'portal'], $user, $first->refresh());
            $claims = array_map(fn ($kind) => app(Claims::class)->submit($ticket, $user, $kind, '5', 'x'), ['loss', 'damage']);
            app(Claims::class)->approve($claims[0], $this->owner($tenant), '5', null);
            app(Claims::class)->pay($claims[0], $this->owner($tenant), null, null, null, $this->id());
            app(Claims::class)->decline($claims[1], $this->owner($tenant), 'x');
            app(Tickets::class)->staffAnswers($ticket, $this->owner($tenant), 'x', [], 'solved');

            return $ticket;
        });
        $this->visit($tenant, $user, ['/merchant/support', '/merchant/support/new', "/merchant/support/{$ticket->ulid}"]);
        $this->in($tenant, function () use ($ticket) {
            app(Tickets::class)->customerAnswers($ticket, null, 'x', []);
            Ticket::query()->update(['state' => 'closed']);
        });
        $this->visit($tenant, $user, ["/merchant/support/{$ticket->ulid}"]);
        $this->visit($tenant, $customer, ['/account/support', '/account/support/new']);

        $this->assertSame([], array_keys($missing));
    }

    /** Collected, handed in with a difference, settled, invoiced and paid. */
    private function money(Tenant $tenant, Branch $origin, Rider $rider, Merchant $merchant, User $user): void
    {
        $this->merchantBank($tenant, $merchant);
        $cash = $this->cashOf($tenant, $origin, $rider, ['merchant' => $merchant->ulid, 'payment_method' => 'account', 'cod_amount' => '900']);
        [$settlement, $invoice, $payment] = $this->in($tenant, function () use ($tenant, $merchant, $cash, $origin) {
            $s = app(Settlements::class)->prepare($this->owner($tenant), $merchant, 'PKR', ['collections' => [$cash->ulid], 'charges' => true, 'adjustments' => [['description' => 'x', 'amount' => '-5']]], $this->id());
            app(Settlements::class)->approve($this->staff($tenant, 'finance_manager'), $s);
            app(Payouts::class)->settlementInCash($this->owner($tenant), $s->refresh(), $this->pkr('10'), $origin, 'x', $this->id());
            $invoice = Invoice::query()->latest('id')->first();
            app(Invoicing::class)->note($this->owner($tenant), $invoice, 'credit_note', '10', 'x', $this->id());

            return [$s, $invoice, Payment::query()->first()];
        });
        $this->delivered($tenant, $origin, $rider, ['cod_amount' => '300']);
        $this->handIn($tenant, $rider, $origin);
        $this->delivered($tenant, $origin, $rider, ['cod_amount' => '400']);
        $this->visit($tenant, $user, ['/merchant/money', '/merchant/settlements', "/merchant/settlements/{$settlement->ulid}", "/merchant/settlements/{$settlement->ulid}/pdf", '/merchant/invoices', "/merchant/invoices/{$invoice->ulid}", "/merchant/invoices/{$invoice->ulid}/pdf", "/merchant/invoices/receipts/{$payment->ulid}", '/merchant/prices', '/merchant/bank']);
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

        foreach ([resource_path('js/site.js'), resource_path('js/booking.js'), resource_path('js/branch-map.js'), ...glob(resource_path('js/booking/*.vue')), resource_path('js/modules/scan.js'), resource_path('js/modules/hand-over.js')] as $file) {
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
                // Texts chosen inside the call: __($late ? 'Late' : 'On time'), __(['a' => 'One'][$x] ?? 'Other').
                preg_match_all('/__\((?=[^\'")])((?:[^()]|\([^()]*\))*)\)/', $code, $chosen);
                preg_match_all('/(?:=>|\?\?|\?|(?<!:):)\s*\'([A-Z][^\']*)\'/', implode("\n", $chosen[1]), $choices);
                $keys = [...$keys, ...array_map(fn ($x) => stripslashes(end($x)), $calls), ...$labels[1], ...$choices[1]];
            }
        }

        return array_values(array_filter(array_unique($keys), fn ($key) => preg_match('/[a-z]/i', $key)));
    }
}
