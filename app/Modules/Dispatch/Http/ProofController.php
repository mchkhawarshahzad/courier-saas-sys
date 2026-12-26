<?php

namespace App\Modules\Dispatch\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Dispatch\DeliveryCodes;
use App\Modules\Dispatch\DeliveryRecorder;
use App\Modules\Dispatch\Models\DeliverySettings;
use App\Modules\Dispatch\Models\ProofOfDelivery;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Proof of delivery: recorded at the counter, shown and downloaded by whoever may see the shipment. */
class ProofController
{
    public function __construct(private readonly TenantStorage $storage) {}

    /** A hand-over without a run: at the counter, or by a partner. */
    public function create(Shipment $shipment): View
    {
        return view('tenant.shipments.hand-over', ['shipment' => $shipment->load('pieces'), 'back' => $shipment->category === StatusCategory::Returning, 'operation' => (string) Str::uuid(), 'settings' => DeliverySettings::current()]);
    }

    public function store(Request $request, Shipment $shipment, DeliveryRecorder $recorder): RedirectResponse
    {
        $data = $request->validate(['from' => ['required', 'string', 'max:40']]);
        $recorder->deliver($shipment, $request->user(), [...HandOverForm::read($request), 'expected' => $data['from']]);

        return redirect()->route('tenant.shipments.show', $shipment)->with('status', __('Hand-over saved.'));
    }

    /** Read out by phone when the receiver has no email. Shown once. */
    public function code(Shipment $shipment, DeliveryCodes $codes): RedirectResponse
    {
        if ($shipment->isClosed()) {
            throw new DomainRuleViolation(__('This shipment is closed.'));
        }

        return back()->with('delivery_code', $codes->issue($shipment));
    }

    public function file(Shipment $shipment, string $proof, string $kind): StreamedResponse
    {
        return $this->storage->response($this->find($shipment, $proof)->{$kind} ?? abort(404));
    }

    public function pdf(Shipment $shipment, string $proof, TenantContext $context): Response
    {
        $found = $this->find($shipment, $proof);
        $image = function (string $kind) use ($found): ?string {
            $file = $found->{$kind};

            if ($file === null) {
                return null;
            }

            $path = $this->storage->toTemporaryFile($file);

            try {
                return "data:{$file->mime_type};base64,".base64_encode((string) file_get_contents($path));
            } finally {
                @unlink($path);
            }
        };
        $pdf = new Dompdf(new Options(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'tempDir' => sys_get_temp_dir()]));
        $pdf->setPaper('A4');
        $pdf->loadHtml(view('tenant.shipments.proof-pdf', ['s' => $shipment->load('service', 'pieces'), 'proof' => $found, 'company' => $context->tenantOrFail(), 'signature' => $image('signature'), 'photo' => $image('photo')])->render());
        $pdf->render();

        return response((string) $pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$shipment->tracking_no.'-proof.pdf"']);
    }

    private function find(Shipment $shipment, string $ulid): ProofOfDelivery
    {
        return $shipment->proofs()->with(['signature', 'photo'])->whereNull('voided_at')->where('ulid', $ulid)->firstOrFail();
    }
}
