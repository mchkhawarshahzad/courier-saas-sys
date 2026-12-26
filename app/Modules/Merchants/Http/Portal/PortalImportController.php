<?php

namespace App\Modules\Merchants\Http\Portal;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Merchants\Enums\MerchantStatus;
use App\Modules\Merchants\Models\Address;
use App\Modules\Shipments\Booker;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\Http\ImportController;
use App\Modules\Shipments\Import\ImportColumns;
use App\Modules\Shipments\Models\Import;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\ShipmentBooker;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The same import as staff use, booked for the merchant and from one of its addresses. */
class PortalImportController extends ImportController
{
    public function index(Request $request): View
    {
        return view('portal.imports', [
            'imports' => Import::query()->visibleTo($request->user())->with(['file', 'user'])->latest('id')->paginate(15),
            'places' => Address::query()->ownedBy($request->user())->places()->get()->mapWithKeys(fn (Address $a) => [$a->ulid => $a->title().' · '.$a->oneLine()]),
            'services' => ServiceType::query()->where('is_active', true)->orderBy('name')->get(),
            'columns' => $this->columns(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user->merchant->status !== MerchantStatus::Active) {
            throw new DomainRuleViolation(__('Your merchant account is not active yet.'));
        }

        $data = $request->validate(['file' => self::FILE, 'address' => ['required', 'string', 'size:26'], 'again' => ['nullable', 'boolean']], $this->messages(), ['address' => __('address')]);
        $place = Address::query()->ownedBy($user)->places()->where('ulid', $data['address'])->first() ?? throw new DomainRuleViolation(__('Choose the address where we collect.'));
        $origin = app(ShipmentBooker::class)->originFor(app(BookingCatalogue::class), Booker::of($user), $place->contact());

        return redirect()->route('tenant.portal.imports.show', $this->importer->upload($user, $request->file('file'), $origin, $user->merchant, $request->boolean('again'), $place));
    }

    protected function columns(): array
    {
        return array_diff_key(ImportColumns::COLUMNS, array_flip(ImportColumns::STAFF));
    }
}
