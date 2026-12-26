<?php

namespace App\Modules\Merchants\Http\Portal;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\Regions;
use App\Modules\Merchants\Enums\MerchantStatus;
use App\Modules\Merchants\MerchantDocuments;
use App\Modules\Merchants\MerchantManager;
use App\Modules\Merchants\Models\MerchantDocument;
use App\Modules\Shipments\BookingRules;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The merchant's own details and the documents that prove them. */
class BusinessController
{
    public function __construct(private readonly MerchantDocuments $documents) {}

    public function edit(Request $request): View
    {
        $merchant = $request->user()->merchant;

        return view('portal.business', [
            'merchant' => $merchant, 'documents' => $merchant->documents()->with('file')->get(), 'missing' => PortalController::missing($merchant),
            'countries' => Regions::countries(), 'locked' => $merchant->status === MerchantStatus::Active,
        ]);
    }

    public function update(Request $request, MerchantManager $merchants): RedirectResponse
    {
        $merchant = $request->user()->merchant;
        $rules = [
            'contact_name' => ['required', 'string', 'max:120'], ...collect(BookingRules::contact())->except(['name', 'company'])->all(),
            'website' => ['nullable', 'url:http,https', 'max:191'],
        ];

        // What was verified stays as it was approved; the company changes it on request.
        if ($merchant->status !== MerchantStatus::Active) {
            $rules += ['business_name' => ['required', 'string', 'max:160'], 'tax_number' => ['nullable', 'string', 'max:60']];
        }

        $merchants->update($merchant, $request->validate($rules, ['regex' => __('The :attribute is not valid.')], ['line1' => __('address'), 'business_name' => __('business name'), 'contact_name' => __('contact person')]));

        return back()->with('status', __('Details saved.'));
    }

    public function upload(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(MerchantDocument::TYPES))],
            'file' => ['required', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png,webp', 'extensions:pdf,jpg,jpeg,png,webp'],
        ]);
        $this->documents->upload($request->user(), $data['type'], $request->file('file'));

        return back()->with('status', __('Document received. We check it and tell you the result.'));
    }

    public function download(Request $request, MerchantDocument $document, TenantStorage $storage): StreamedResponse
    {
        abort_unless($document->merchant_id === $request->user()->merchant_id, 404);

        return $storage->download($document->file);
    }

    public function destroy(Request $request, MerchantDocument $document): RedirectResponse
    {
        abort_unless($document->merchant_id === $request->user()->merchant_id, 404);

        if ($document->status === 'accepted') {
            throw new DomainRuleViolation(__('An accepted document stays on file.'));
        }

        $this->documents->remove($document);

        return back()->with('status', __('Document removed.'));
    }
}
