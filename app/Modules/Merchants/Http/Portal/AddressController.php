<?php

namespace App\Modules\Merchants\Http\Portal;

use App\Core\Support\Regions;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Http\AuthArea;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\AddressBook;
use App\Modules\Merchants\Models\Address;
use App\Modules\Shipments\BookingRules;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Stores and pickup points, and the address book of recipients. Merchants and customers share it. */
class AddressController
{
    public function __construct(private readonly AddressBook $book, private readonly TenantContext $context) {}

    public function index(Request $request): View
    {
        $list = $this->list($request);
        $term = mb_substr(trim((string) $request->query('q')), 0, 100);
        $addresses = Address::query()->ownedBy($request->user())
            ->when($list === 'places', fn ($q) => $q->places(), fn ($q) => $q->where('kind', Address::RECIPIENT)->orderBy('name')->orderBy('id'))
            ->when($term !== '', fn ($q) => $q->whereAny(['name', 'company', 'phone', 'city', 'label'], 'like', '%'.addcslashes($term, '%_\\').'%'));

        return view('portal.addresses.index', [
            'list' => $list, 'layout' => app(AuthArea::class)->layout(), 'term' => $term,
            'addresses' => $addresses->paginate($list === 'places' ? 200 : 25)->withQueryString(),
        ]);
    }

    public function create(Request $request): View
    {
        return $this->form($request, new Address(['country' => $this->context->tenantOrFail()->country, 'kind' => 'pickup']));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->book->save($request->user(), null, $this->validated($request));

        return redirect()->to($this->url($request, 'index'))->with('status', __('Address saved.'));
    }

    public function edit(Request $request, Address $address): View
    {
        $this->belongs($request, $address);

        return $this->form($request, $address);
    }

    public function update(Request $request, Address $address): RedirectResponse
    {
        $this->belongs($request, $address);
        $this->book->save($request->user(), $address, $this->validated($request));

        return redirect()->to($this->url($request, 'index'))->with('status', __('Address saved.'));
    }

    public function destroy(Request $request, Address $address): RedirectResponse
    {
        $this->belongs($request, $address);
        $this->book->remove($request->user(), $address);

        return redirect()->to($this->url($request, 'index'))->with('status', __('Address removed.'));
    }

    /** For the booking form. */
    public function search(Request $request): JsonResponse
    {
        $term = mb_substr(trim((string) $request->query('q')), 0, 100);

        return response()->json(Address::query()->ownedBy($request->user())->where('kind', Address::RECIPIENT)
            ->when($term !== '', fn ($q) => $q->whereAny(['name', 'company', 'phone', 'city'], 'like', '%'.addcslashes($term, '%_\\').'%'))
            ->orderBy('name')->limit(8)->get()->map(fn (Address $a) => ['value' => $a->ulid, 'label' => $a->title(), 'hint' => $a->city.', '.$a->phone, 'contact' => $a->contact()]));
    }

    private function list(Request $request): string
    {
        return $request->routeIs('*.recipients.*') ? 'recipients' : 'places';
    }

    private function belongs(Request $request, Address $address): void
    {
        abort_unless(($address->kind === Address::RECIPIENT) === ($this->list($request) === 'recipients'), 404);
    }

    private function url(Request $request, string $page, mixed $parameters = []): string
    {
        return app(AuthArea::class)->route("{$this->list($request)}.{$page}", $parameters);
    }

    private function form(Request $request, Address $address): View
    {
        return view('portal.addresses.form', [
            'address' => $address, 'list' => $this->list($request), 'layout' => app(AuthArea::class)->layout(), 'countries' => Regions::countries(),
            'kinds' => array_map(__(...), $this->kinds($request->user())), 'back' => $this->url($request, 'index'),
            'action' => $address->exists ? $this->url($request, 'update', $address) : $this->url($request, 'store'),
        ]);
    }

    /** @return array<string, string> */
    private function kinds(User $user): array
    {
        return $user->type === UserType::Merchant ? Address::PLACES : ['pickup' => Address::PLACES['pickup']];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $isPlace = $this->list($request) === 'places';
        $data = $request->validate([
            'label' => ['nullable', 'string', 'max:80'], ...BookingRules::contact(),
            ...($isPlace ? ['kind' => ['required', Rule::in(array_keys($this->kinds($request->user())))], 'is_default' => ['nullable', 'boolean']] : []),
        ], ['regex' => __('The :attribute is not valid.')], ['line1' => __('address')]);

        return [...$data, 'kind' => $isPlace ? $data['kind'] : Address::RECIPIENT, 'is_default' => $isPlace && $request->boolean('is_default')];
    }
}
