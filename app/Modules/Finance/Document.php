<?php

namespace App\Modules\Finance;

use App\Tenancy\TenantContext;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;

/** A4 papers: invoices, settlement statements and receipts. */
class Document
{
    public function __construct(private readonly TenantContext $context) {}

    /** @param  array<string, mixed>  $data */
    public function pdf(string $view, string $number, array $data): Response
    {
        return self::render($view, $number, [...$data, 'company' => $this->context->tenantOrFail(), 'settings' => Models\FinanceSettings::current()]);
    }

    /** @param  array<string, mixed>  $data */
    public static function render(string $view, string $number, array $data): Response
    {
        $pdf = new Dompdf(new Options(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'tempDir' => sys_get_temp_dir()]));
        $pdf->setPaper('A4');
        $pdf->loadHtml(view($view, [...$data, 'number' => $number])->render());
        $pdf->render();

        return response((string) $pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$number.'.pdf"']);
    }
}
