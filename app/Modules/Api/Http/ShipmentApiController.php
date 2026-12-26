<?php

namespace App\Modules\Api\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Customs\Customs;
use App\Modules\Customs\CustomsRules;
use App\Modules\Customs\Http\CustomsController;
use App\Modules\Customs\Models\CustomsDeclaration;
use App\Modules\Customs\Models\CustomsItem;
use App\Modules\Dispatch\Http\ProofController;
use App\Modules\Dispatch\Models\ProofOfDelivery;
use App\Modules\Finance\Document;
use App\Modules\Merchants\MerchantRequests;
use App\Modules\Pricing\PriceBook;
use App\Modules\Shipments\Booker;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentBooker;
use App\Tenancy\TenantContext;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response as AnyResponse;

class ShipmentApiController
{
    public const BULK = 100;

    private const PARTS = ['service', 'pieces', 'charges'];

    public function __construct(private readonly Shape $shape) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['nullable', 'string', 'max:40'], 'order_ref' => ['nullable', 'string', 'max:80'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], ...Page::rules(),
        ]);

        return Page::of(Shipment::query()->visibleTo($request->user())->with(self::PARTS)
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))->when($f['order_ref'] ?? null, fn ($q, $v) => $q->where('order_ref', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', Page::moment($v)))->when($f['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<', Page::moment($v))), $request, $this->shape->shipment(...));
    }

    public function store(Request $request, ShipmentBooker $booker, BookingInput $input, BookingCatalogue $catalogue): JsonResponse
    {
        $data = $input->read($request->json()->all(), $request->user(), $catalogue);
        $shipment = $booker->book($data, $request->user(), 'api', $request->attributes->get('operation_id'), $catalogue);

        return response()->json(['data' => $this->shape->shipment($shipment->load(self::PARTS))], 201);
    }

    /** Either every shipment is booked or none is. */
    public function bulk(Request $request, ShipmentBooker $booker, BookingInput $input, BookingCatalogue $catalogue): JsonResponse
    {
        $rows = Validator::make($request->json()->all(), ['shipments' => ['required', 'array', 'list', 'min:1', 'max:'.self::BULK], 'shipments.*' => ['array']])->validate()['shipments'];
        $actor = Booker::of($request->user());
        $prepared = $errors = [];

        foreach (array_keys($rows) as $i) {
            try {
                $data = $input->read($request->json()->all()['shipments'][$i], $request->user(), $catalogue);
                $prepared[Uuid::uuid5($request->attributes->get('operation_id'), (string) $i)->toString()] = $booker->prepare($data, $actor, $catalogue);
            } catch (ValidationException $e) {
                foreach ($e->errors() as $field => $messages) {
                    $errors["shipments.{$i}.{$field}"] = $messages;
                }
            } catch (DomainRuleViolation $e) {
                $errors["shipments.{$i}"] = [$e->getMessage()];
            }
        }

        if ($errors !== []) {
            return ApiError::response(422, 'invalid', 'Nothing was booked. Correct the shipments named in "errors".', $errors);
        }

        $booked = Shipment::query()->with(self::PARTS)->findMany(array_map(fn (Shipment $s) => $s->id, $booker->persist($prepared, $actor, 'api', $catalogue)))->sortBy('id');

        return response()->json(['data' => $booked->map($this->shape->shipment(...))->values()], 201);
    }

    public function show(Request $request, string $number): JsonResponse
    {
        return response()->json(['data' => $this->shape->shipment($this->find($request, $number)->load(self::PARTS))]);
    }

    public function tracking(Request $request, string $number): JsonResponse
    {
        return response()->json(['data' => $this->shape->tracking($this->find($request, $number)->load('events.branch'))]);
    }

    /** The company decides, as with a request from the portal. */
    public function cancel(Request $request, string $number, MerchantRequests $requests): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $asked = $requests->ask($request->user(), 'cancellation', [$this->find($request, $number)->ulid], $data);

        return response()->json(['data' => $this->shape->request($asked->refresh()->load('shipments', 'address'))], 202);
    }

    public function label(Request $request, string $number, TenantContext $context): AnyResponse
    {
        $format = $request->validate(['format' => ['nullable', Rule::in(['pdf', 'html'])]])['format'] ?? 'pdf';
        $shipment = $this->find($request, $number)->load(['pieces', 'service', 'parcelCategory', 'origin', 'destination', 'merchant', 'charges']);

        if ($format === 'html') {
            return response()->view('tenant.shipments.print-labels', ['shipments' => collect([$shipment]), 'paper' => 'label', 'fixed' => true]);
        }

        $pdf = new Dompdf(new Options(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'tempDir' => sys_get_temp_dir()]));
        $pdf->setPaper([0, 0, 283.46, 425.2]);
        $pdf->loadHtml(view('api.label', ['s' => $shipment, 'company' => $context->tenantOrFail()])->render());
        $pdf->render();

        return new Response((string) $pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$shipment->tracking_no.'.pdf"']);
    }

    public function proof(Request $request, string $number): JsonResponse
    {
        $proof = $this->proofOf($this->find($request, $number));
        $link = fn (string $file) => route('api.shipments.proof.file', [$number, $file]);

        return response()->json(['data' => [
            'delivered_at' => Shape::time($proof->delivered_at), 'recipient' => $proof->recipient, 'relation' => $proof->relation, 'code_checked' => $proof->code_verified_at !== null, 'note' => $proof->note,
            'latitude' => $proof->latitude, 'longitude' => $proof->longitude,
            'files' => ['pdf' => $link('pdf'), 'signature' => $proof->signature_file_id ? $link('signature') : null, 'photo' => $proof->photo_file_id ? $link('photo') : null],
        ]]);
    }

    public function proofFile(Request $request, string $number, string $file, ProofController $proofs, TenantContext $context): AnyResponse
    {
        $shipment = $this->find($request, $number);
        $proof = $this->proofOf($shipment)->ulid;

        return $file === 'pdf' ? $proofs->pdf($shipment, $proof, $context) : $proofs->file($shipment, $proof, $file);
    }

    public function customs(Request $request, string $number, Customs $customs, PriceBook $book): JsonResponse
    {
        return $this->declared($this->abroad($request, $number), $customs, $book);
    }

    /** Replaces the declaration as a whole, so sending the same one twice changes nothing. */
    public function declare(Request $request, string $number, Customs $customs, PriceBook $book, BookingInput $input): JsonResponse
    {
        $shipment = $this->abroad($request, $number);
        $given = $input->tidy($request->json()->all());
        $given['items'] = is_array($given['items'] ?? null) ? CustomsRules::tidy($given['items']) : null;

        if ($unknown = array_diff(array_keys($given), CustomsRules::FIELDS)) {
            throw ValidationException::withMessages(array_fill_keys(array_map(strval(...), $unknown), ['This field is not known.']));
        }

        $customs->declare($shipment, $request->user(), Validator::make($given, CustomsRules::rules($book), CustomsRules::messages(), CustomsRules::names())->validate());

        return $this->declared($shipment, $customs, $book);
    }

    public function customsPaper(Request $request, string $number, string $paper, Document $document): Response
    {
        return CustomsController::pdf($this->abroad($request, $number), $paper, $document);
    }

    private function declared(Shipment $shipment, Customs $customs, PriceBook $book): JsonResponse
    {
        $declaration = CustomsDeclaration::query()->where('shipment_id', $shipment->id)->with('items', 'shipment')->first();
        $estimate = $declaration ? $customs->estimate($declaration, $book) : null;

        return response()->json(['data' => [
            'missing' => $customs->missing($shipment),
            'declaration' => $declaration ? [
                ...$declaration->only('incoterm', 'reason', 'currency', 'invoice_number', 'sender_tax_number', 'receiver_tax_number', 'note'), 'invoice_date' => $declaration->invoice_date->toDateString(),
                'items' => $declaration->items->map(fn (CustomsItem $i) => $i->only('description', 'hs_code', 'origin', 'quantity', 'weight', 'unit_value'))->all(), 'total' => Shape::money($declaration->total()),
            ] : null,
            'estimate' => $estimate ? ['duty' => Shape::money($estimate['duty']), 'tax' => Shape::money($estimate['tax']), 'payer' => $estimate['payer'], 'without_rate' => $estimate['unknown']] : null,
        ]]);
    }

    private function abroad(Request $request, string $number): Shipment
    {
        $shipment = $this->find($request, $number);

        return Customs::needed($shipment) ? $shipment : throw new DomainRuleViolation(__('This shipment stays in its country and needs no customs declaration.'));
    }

    private function proofOf(Shipment $shipment): ProofOfDelivery
    {
        return $shipment->proofs()->whereNull('voided_at')->reorder('id', 'desc')->first() ?? abort(404);
    }

    private function find(Request $request, string $number): Shipment
    {
        return Shipment::query()->visibleTo($request->user())->where('tracking_no', strtoupper($number))->first() ?? abort(404);
    }
}
