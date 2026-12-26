<?php

namespace App\Modules\Customs\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\Regions;
use App\Modules\Customs\Customs;
use App\Modules\Customs\CustomsRules;
use App\Modules\Customs\Models\CustomsDeclaration;
use App\Modules\Customs\Models\CustomsDocument;
use App\Modules\Finance\Document;
use App\Modules\Identity\Http\AuthArea;
use App\Modules\Pricing\PriceBook;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The declaration of one shipment, for staff, merchants and customers alike. */
class CustomsController
{
    public const PAPERS = ['commercial-invoice', 'customs-declaration'];

    public function __construct(private readonly Customs $customs, private readonly AuthArea $area) {}

    public static function routes(): void
    {
        Route::get('/', 'show')->name('show');
        Route::put('/', 'update')->name('update');
        Route::post('/documents', 'attach')->name('attach');
        Route::get('/documents/{document}', 'file')->name('file');
        Route::delete('/documents/{document}', 'detach')->name('detach');
        Route::get('/{paper}', 'paper')->whereIn('paper', self::PAPERS)->name('paper');
    }

    public function show(Request $request, Shipment $shipment, PriceBook $book): View
    {
        $this->authorizeSight($request, $shipment);
        $declaration = CustomsDeclaration::query()->where('shipment_id', $shipment->id)->with('items', 'shipment')->first();
        $needs = [];

        try {
            $missing = $this->customs->missing($shipment);
            $needs = $declaration ? $this->customs->check($shipment->receiver_country, $declaration->items->map(fn ($i) => [$i->description, $i->hs_code])->all()) : [];
            $refused = null;
        } catch (DomainRuleViolation $e) {
            [$missing, $refused] = [[], $e->getMessage()];
        }

        return view('customs.show', [
            's' => $shipment, 'd' => $declaration, 'missing' => $missing, 'refused' => $refused, 'needs' => $needs, 'open' => $this->customs->mayEdit($shipment), 'may' => $this->mayChange($request),
            'documents' => CustomsDocument::query()->where('shipment_id', $shipment->id)->with('file')->orderBy('id')->get(), 'estimate' => $declaration ? $this->customs->estimate($declaration, $book) : null,
            'currencies' => $book->currencies(), 'countries' => Regions::countries(),
        ]);
    }

    public function update(Request $request, Shipment $shipment, PriceBook $book): RedirectResponse
    {
        $this->authorizeSight($request, $shipment);
        abort_unless($this->mayChange($request), 403);
        $request->merge(['items' => CustomsRules::tidy((array) $request->input('items', []))]);
        $this->customs->declare($shipment, $request->user(), $request->validate(CustomsRules::rules($book), CustomsRules::messages(), CustomsRules::names()));

        return redirect($this->area->route('shipments.customs.show', $shipment))->with('status', __('The declaration is saved.'));
    }

    public function attach(Request $request, Shipment $shipment): RedirectResponse
    {
        $this->authorizeSight($request, $shipment);
        abort_unless($this->mayChange($request), 403);
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120']]);
        $this->customs->attach($shipment, $request->user(), $data['name'], $data['file']);

        return back()->with('status', __('Document added.'));
    }

    public function file(Request $request, Shipment $shipment, CustomsDocument $document, TenantStorage $storage): StreamedResponse
    {
        $this->authorizeSight($request, $shipment, $document);

        return $storage->download($document->file);
    }

    public function detach(Request $request, Shipment $shipment, CustomsDocument $document): RedirectResponse
    {
        $this->authorizeSight($request, $shipment, $document);
        abort_unless($this->mayChange($request), 403);
        $this->customs->detach($shipment, $document);

        return back()->with('status', __('Document removed.'));
    }

    public function paper(Request $request, Shipment $shipment, string $paper, Document $document): Response
    {
        $this->authorizeSight($request, $shipment);

        return self::pdf($shipment, $paper, $document);
    }

    public static function pdf(Shipment $shipment, string $paper, Document $document): Response
    {
        $declaration = CustomsDeclaration::query()->where('shipment_id', $shipment->id)->with('items')->firstOrFail();

        // Customs of another country reads it, so it is in English whatever the sender's language is.
        app()->setLocale('en');

        return $document->pdf('customs.'.$paper, ($paper === 'commercial-invoice' ? $declaration->invoice_number : null) ?? $shipment->awb_no, ['s' => $shipment, 'd' => $declaration]);
    }

    private function mayChange(Request $request): bool
    {
        return match (true) {
            $this->area->isPublic() => ! $request->routeIs('tenant.portal.*') || $request->user()->hasPermission('portal.book'),
            default => $request->user()->hasPermission('shipments.update'),
        };
    }

    private function authorizeSight(Request $request, Shipment $shipment, ?CustomsDocument $document = null): void
    {
        abort_unless(Customs::needed($shipment) && Shipment::query()->visibleTo($request->user())->whereKey($shipment->id)->exists() && ($document === null || $document->shipment_id === $shipment->id), 404);
    }
}
