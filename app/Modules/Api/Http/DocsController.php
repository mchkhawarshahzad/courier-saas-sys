<?php

namespace App\Modules\Api\Http;

use App\Modules\Shipments\BookingCatalogue;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The documentation of the API, made from the same file that the tests compare answers with. */
class DocsController
{
    public const CLIENTS = ['php' => ['PHP', 'courier.php'], 'javascript' => ['JavaScript', 'courier.mjs'], 'python' => ['Python', 'courier.py']];

    public function __construct(private readonly TenantContext $context) {}

    public function show(BookingCatalogue $catalogue): View
    {
        return view('site.developers', ['api' => $this->description(), 'clients' => self::CLIENTS, 'service' => $catalogue->services->firstWhere('code', 'STD')->code ?? $catalogue->services->first()->code ?? 'STD']);
    }

    public function openapi(): JsonResponse
    {
        return response()->json($this->description(), 200, ['Access-Control-Allow-Origin' => '*'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function client(string $language): BinaryFileResponse
    {
        return response()->download(resource_path('clients/'.self::CLIENTS[$language][1]), null, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** @return array<string, mixed> */
    private function description(): array
    {
        $company = $this->context->tenantOrFail();

        return File::getRequire(app_path('Modules/Api/openapi.php'))(rtrim($company->url(), '/'), $company->name);
    }
}
