<?php

namespace App\Modules\Shops\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\Credentials;
use App\Modules\Merchants\Models\Address;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shops\ImportOrders;
use App\Modules\Shops\Models\Integration;
use App\Modules\Shops\Models\IntegrationLog;
use App\Modules\Shops\Models\IntegrationOrder;
use App\Modules\Shops\ShopCatalogue;
use App\Modules\Shops\ShopOrders;
use App\Modules\Shops\Shops;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/** Shops of a merchant and their orders, in the portal. */
class ShopController
{
    /** One click books this many at most, while the person waits. */
    private const AT_ONCE = 50;

    public function __construct(private readonly Shops $shops, private readonly ShopOrders $orders) {}

    public function index(Request $request): View
    {
        $shops = Integration::query()->where('merchant_id', $request->user()->merchant_id)->whereNull('removed_at')->withCount(['orders as waiting_count' => fn ($q) => $q->whereIn('state', ['waiting', 'problem'])])->orderBy('id')->get();

        return view('portal.shops.index', ['shops' => $shops, 'allowed' => $this->shops->allowed(), 'adapters' => ShopCatalogue::ALL, 'chosen' => $chosen = $request->query('add'), ...(isset(ShopCatalogue::ALL[$chosen]) ? $this->choices($request) : [])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $provider = $request->validate(['provider' => ['required', Rule::in(array_keys(ShopCatalogue::ALL))]])['provider'];
        $d = $this->validated($request, $provider, null);
        $shop = $this->shops->add($request->user(), $request->user()->merchant, $provider, $d['name'], $d['store_url'] ?? null, $d['credentials'], $d['settings']);
        $to = redirect()->route('tenant.portal.shops.show', $shop);

        // Our extension must know the secret first, which only exists now.
        return match ($provider) {
            'opencart' => redirect()->route('tenant.portal.shops.edit', $shop)->with('status', __('Saved. Now set up the extension in OpenCart as described here.')),
            'custom' => $to->with('status', __('Saved. Your website can send orders now.')),
            default => $this->verified($shop, $to),
        };
    }

    public function show(Request $request, Integration $shop): View
    {
        $this->own($request, $shop);
        $state = $request->validate(['state' => ['nullable', Rule::in([...array_keys(IntegrationOrder::STATES), 'untold'])]])['state'] ?? 'waiting';

        return view('portal.shops.show', [
            'shop' => $shop, 'state' => $state, 'counts' => $shop->orders()->selectRaw('state, count(*) as n')->groupBy('state')->pluck('n', 'state'), 'untold' => $shop->orders()->where('tell_state', 'failed')->count(),
            'orders' => $shop->orders()->with('shipment')->when($state === 'untold', fn ($q) => $q->where('tell_state', 'failed'), fn ($q) => $q->whereIn('state', $state === 'waiting' ? ['waiting', 'problem'] : [$state]))->orderByDesc('id')->paginate(50)->withQueryString(),
        ]);
    }

    public function edit(Request $request, Integration $shop): View
    {
        $this->own($request, $shop);

        return view('portal.shops.edit', ['shop' => $shop, 'adapter' => $shop->adapter(), ...$this->choices($request)]);
    }

    public function update(Request $request, Integration $shop): RedirectResponse
    {
        $this->own($request, $shop);
        $d = $this->validated($request, $shop->provider, $shop);
        $before = [$shop->store_url, $shop->credentials];
        $this->shops->change($shop, $d['name'], $d['store_url'] ?? null, $d['credentials'], $d['settings']);
        $to = redirect()->route('tenant.portal.shops.show', $shop)->with('status', __('Saved.'));

        return $shop->provider === 'custom' || $before == [$shop->store_url, $shop->credentials] ? $to : $this->verified($shop, $to);
    }

    public function check(Request $request, Integration $shop): RedirectResponse
    {
        $this->own($request, $shop);

        return $this->verified($shop, back());
    }

    public function pause(Request $request, Integration $shop): RedirectResponse
    {
        $this->own($request, $shop);

        if ($request->boolean('active') && $shop->provider !== 'custom') {
            return $this->verified($shop, back());
        }

        $this->shops->pause($shop, $request->boolean('active'));

        return back()->with('status', $request->boolean('active') ? __('The shop is in use again.') : __('Paused. New orders are not taken until you continue.'));
    }

    public function import(Request $request, Integration $shop): RedirectResponse
    {
        $this->own($request, $shop);
        $days = (int) $request->validate(['days' => ['required', 'integer', 'min:1', 'max:60']])['days'];

        if (! $shop->is_active) {
            throw new DomainRuleViolation(__('Check the connection first.'));
        }

        ImportOrders::dispatch($shop->id, null, now()->subDays($days)->timestamp);

        return back()->with('status', __('We are asking the shop. Orders appear here in a moment.'));
    }

    /** Book or leave out several orders at once. */
    public function many(Request $request, Integration $shop): RedirectResponse
    {
        $this->own($request, $shop);
        $d = $request->validate(['do' => ['required', Rule::in(['book', 'ignore', 'restore'])], 'orders' => ['required', 'array', 'max:'.self::AT_ONCE], 'orders.*' => ['string']], ['orders.required' => __('Choose at least one order.'), 'orders.max' => __('Choose at most :max orders at once.')]);
        $found = $shop->orders()->whereIn('ulid', $d['orders'])->orderBy('id')->get();

        if ($d['do'] !== 'book') {
            $found->each(fn (IntegrationOrder $o) => $this->orders->ignore($o, $d['do'] === 'ignore'));

            return back()->with('status', __('Saved.'));
        }

        $booked = $found->filter(fn (IntegrationOrder $o) => $this->orders->book($o)->state === 'booked')->count();
        $left = $found->count() - $booked;

        return back()->with($left > 0 ? 'error' : 'status', trim(($booked > 0 ? trans_choice(':count order booked.|:count orders booked.', $booked).' ' : '').($left > 0 ? trans_choice(':count order could not be booked. See the reason in the list.|:count orders could not be booked. See the reasons in the list.', $left) : '')));
    }

    public function order(Request $request, Integration $shop, IntegrationOrder $order, BookingCatalogue $catalogue): View
    {
        $this->own($request, $shop, $order);

        return view('portal.shops.order', ['shop' => $shop, 'order' => $order->load('shipment'), 'o' => $order->data, 'cod' => $order->data !== null && ShopOrders::isCashOnDelivery($shop, $order->data), 'services' => $catalogue->services->pluck('name', 'code')->all()]);
    }

    public function correct(Request $request, Integration $shop, IntegrationOrder $order, BookingCatalogue $catalogue): RedirectResponse
    {
        $this->own($request, $shop, $order);
        $rules = BookingRules::rules();
        $contact = array_combine(array_map(fn ($k) => "receiver.{$k}", array_keys(BookingRules::contact())), BookingRules::contact());
        $d = $request->validate([...$contact, 'weight' => $rules['pieces.*.weight'], 'due' => [...$rules['cod_amount'], 'sometimes'], 'service' => ['required', Rule::in($catalogue->services->pluck('code')->all())], 'note' => ['nullable', 'string', 'max:500']], BookingRules::messages(), BookingRules::names());
        $this->orders->correct($order, $d);

        if ($request->boolean('book') && ($order = $this->orders->book($order->refresh()))->state !== 'booked') {
            return back()->with('error', $order->reason);
        }

        return redirect()->route('tenant.portal.shops.show', $shop)->with('status', $request->boolean('book') ? __('The order is booked.') : __('Saved.'));
    }

    public function tell(Request $request, Integration $shop, IntegrationOrder $order): RedirectResponse
    {
        $this->own($request, $shop, $order);

        if ($order->shipment_id === null || $order->tell_state !== 'failed') {
            throw new DomainRuleViolation(__('There is nothing to repeat.'));
        }

        $this->orders->tell($order);

        return back()->with('status', __('We are telling the shop again.'));
    }

    public function log(Request $request, Integration $shop): View
    {
        $this->own($request, $shop);

        return view('portal.shops.log', ['shop' => $shop, 'only' => $request->boolean('errors'), 'rows' => IntegrationLog::query()->where('integration_id', $shop->id)->when($request->boolean('errors'), fn ($q) => $q->where('is_ok', false))->orderByDesc('id')->simplePaginate(50)->withQueryString()]);
    }

    public function destroy(Request $request, Integration $shop): RedirectResponse
    {
        $this->own($request, $shop);
        $this->shops->remove($shop);

        return redirect()->route('tenant.portal.shops.index')->with('status', __('The shop is removed. Shipments stay as they are.'));
    }

    /** The extension for OpenCart, packed as its installer expects it. */
    public function extension(): BinaryFileResponse
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'oc');
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::OVERWRITE);

        foreach (File::allFiles(resource_path('shops/opencart')) as $f) {
            $zip->addFile($f->getPathname(), $f->getRelativePathname());
        }

        $zip->close();

        // The name is also the name of its folder in the shop.
        return response()->download($file, 'courier.ocmod.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    private function verified(Integration $shop, RedirectResponse $to): RedirectResponse
    {
        try {
            $name = Cache::lock("shop-check:{$shop->id}", 60)->block(30, fn () => $this->shops->verify($shop));
        } catch (DomainRuleViolation $e) {
            return redirect()->route('tenant.portal.shops.edit', $shop)->with('error', $e->getMessage());
        }

        return $to->with('status', __('Connected with :name.', ['name' => $name]));
    }

    /** @return array<string, mixed> */
    private function choices(Request $request): array
    {
        $catalogue = app(BookingCatalogue::class);

        return ['services' => $catalogue->services->pluck('name', 'code')->all(), 'places' => Address::query()->ownedBy($request->user())->places()->get()->mapWithKeys(fn (Address $a) => [$a->ulid => $a->label ?: $a->name])->all()];
    }

    /** @return array{name: string, store_url?: string, credentials: array<string, ?string>, settings: array<string, ?string>} */
    private function validated(Request $request, string $provider, ?Integration $shop): array
    {
        $adapter = ShopCatalogue::ALL[$provider];
        $choices = $this->choices($request);
        $d = $request->validate([
            'name' => ['required', 'string', 'max:70'], 'store_url' => [Rule::excludeIf(! $adapter::HAS_URL), 'required', 'string', 'max:300'],
            'book' => ['required', Rule::in(['auto', 'manual'])], 'service' => ['required', Rule::in(array_keys($choices['services']))], 'address' => ['nullable', Rule::in(array_keys($choices['places']))], 'weight' => ['required', 'regex:/^(?!0+(\.0+)?\z)\d{1,5}(\.\d{1,3})?\z/'],
            ...array_map(fn () => ['nullable', 'string', 'max:200'], $adapter::DEFAULTS),
            ...Credentials::rules($adapter::FIELDS, $shop !== null),
        ]);
        $keys = ['book', 'service', 'address', 'weight', ...array_keys($adapter::DEFAULTS)];

        return [...$d, 'credentials' => array_map(fn ($v) => $v === null ? null : trim($v), array_intersect_key($d, $adapter::FIELDS)), 'settings' => array_map(strval(...), array_intersect_key($d, array_flip($keys)))];
    }

    private function own(Request $request, Integration $shop, ?IntegrationOrder $order = null): void
    {
        abort_unless($shop->merchant_id === $request->user()->merchant_id && $shop->removed_at === null && ($order === null || $order->integration_id === $shop->id), 404);
    }
}
