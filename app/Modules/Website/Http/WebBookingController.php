<?php

namespace App\Modules\Website\Http;

use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\AddressBook;
use App\Modules\Shipments\Booker;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\Http\BookingForm;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentBooker;
use App\Modules\Website\Site;
use App\Modules\Website\SitePages;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/** Booking on the public website, by a visitor or a signed-in customer. */
class WebBookingController
{
    public function __construct(private readonly Site $site) {}

    public function create(Request $request, SitePages $pages, BookingForm $form, BookingCatalogue $catalogue): View|RedirectResponse
    {
        $user = $request->user('web');

        if ($user instanceof User && $user->type === UserType::Merchant) {
            return redirect()->route('tenant.portal.book');
        }

        $customer = $this->customer($request);
        $ready = $catalogue->acceptsOnline() && $catalogue->branches->isNotEmpty() && $catalogue->services->isNotEmpty();

        return $pages->standard('book', ['ready' => $ready, 'customer' => $customer, 'props' => $ready ? [...$form->online(
            $customer ? Booker::of($customer) : Booker::visitor(''),
            ['store' => $this->site->path('book'), 'quote' => $this->site->path('book/quote')] + ($customer ? ['recipients' => route('tenant.account.recipients.search')] : []), $request,
        ), 'trap' => true, 'terms' => $this->site->link('page:terms')] : []]);
    }

    public function quote(Request $request, BookingForm $form, BookingCatalogue $catalogue): JsonResponse
    {
        $this->open();

        return $form->quote($request, $this->booker($request), $catalogue);
    }

    public function store(Request $request, ShipmentBooker $shipments, AddressBook $book): JsonResponse
    {
        $this->open();
        $customer = $this->customer($request);
        $input = BookingForm::validated($request, $customer);
        // Money collected at the door is paid out to merchants only.
        unset($input['cod_amount']);

        // Only a program fills in a field nobody can see.
        abort_if(filled($request->input('website')), 422);

        $shipment = $shipments->book($input, $customer ? Booker::of($customer) : Booker::visitor($input['sender']['name']), 'website', $input['operation_id']);

        if ($customer && $request->boolean('remember')) {
            $book->remember($customer, $input['receiver']);
        }

        return response()->json(['url' => $this->signed('booked', $shipment)], 201);
    }

    /** Opened by a signed link, because a visitor has no account to look it up with. */
    public function booked(Request $request, SitePages $pages): View
    {
        $shipment = $this->find($request);

        return $pages->standard('book', ['shipment' => $shipment, 'label' => $this->signed('label', $shipment)]);
    }

    public function label(Request $request): View
    {
        return view('tenant.shipments.print-labels', ['shipments' => collect([$this->find($request)->load(['parcelCategory', 'merchant'])]), 'paper' => $request->query('paper') === 'a4' ? 'a4' : 'label', 'fixed' => true]);
    }

    private function find(Request $request): Shipment
    {
        return Shipment::query()->where('source', 'website')->where('ulid', (string) $request->query('s'))->with(['pieces', 'service', 'origin', 'destination', 'charges'])->firstOrFail();
    }

    private function signed(string $page, Shipment $shipment): string
    {
        $locale = $this->site->locale();
        $main = $this->site->isMain($locale);

        return URL::temporarySignedRoute('tenant.site.'.($main ? '' : 'local.').$page, now()->addDays(30), [...($main ? [] : ['locale' => $locale]), 's' => $shipment->ulid]);
    }

    private function open(): void
    {
        abort_unless($this->site->settings()->offers('booking'), 404);
    }

    private function customer(Request $request): ?User
    {
        $user = $request->user('web');

        return $user instanceof User && $user->type === UserType::Customer && $user->is_active ? $user : null;
    }

    private function booker(Request $request): Booker
    {
        return ($customer = $this->customer($request)) ? Booker::of($customer) : Booker::visitor('');
    }
}
