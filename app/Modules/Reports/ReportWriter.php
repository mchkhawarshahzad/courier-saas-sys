<?php

namespace App\Modules\Reports;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Core\Support\Csv;
use App\Core\Support\LocalTime;
use App\Modules\Reports\Reports\Report;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/** Writes any report to a file, row by row. Money columns are split into amount and currency so they can be summed. */
class ReportWriter
{
    public const PDF_ROWS = 2000;

    public const MIME = ['csv' => 'text/csv', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'pdf' => 'application/pdf'];

    public function __construct(private readonly TenantContext $context) {}

    /** @return int rows written */
    public function write(Report $report, ReportFilters $filters, string $format, string $path): int
    {
        if ($format === 'pdf') {
            return $this->pdf($report, $filters, $path);
        }

        $writer = $format === 'csv' ? new CsvWriter : new XlsxWriter;
        $writer->openToFile($path);
        $headings = [];

        foreach ($report->columns() as $column) {
            array_push($headings, ...(($column[1] ?? '') === 'money' ? [__($column[0]), __($column[0]).' '.__('currency')] : [__($column[0])]));
        }

        $writer->addRow(Row::fromValues($headings));
        $count = 0;

        foreach ($report->rows($filters) as $row) {
            $cells = [];

            foreach ($report->columns() as $key => $column) {
                array_push($cells, ...$this->cells($row[$key], $column[1] ?? 'text', $format));
            }

            $writer->addRow(Row::fromValues($cells));
            $count++;
        }

        $writer->close();

        return $count;
    }

    /** @return list<string|int|float|null> */
    private function cells(mixed $value, string $type, string $format): array
    {
        $number = fn (string $v) => $format === 'csv' ? $v : (float) $v; // Excel stores every number as a float.

        return match (true) {
            $value instanceof Money => [$number($value->amount()), $value->currency],
            $value === null => [$type === 'money' ? null : ''],
            $value instanceof CarbonInterface => [$value->copy()->setTimezone(LocalTime::timezone())->format('Y-m-d H:i')],
            $type === 'number' => [$number((string) $value)],
            default => [$format === 'csv' ? Csv::safe((string) $value) : (string) $value],
        };
    }

    private function pdf(Report $report, ReportFilters $filters, string $path): int
    {
        $count = $report->count($filters);

        if ($count > self::PDF_ROWS) {
            throw new DomainRuleViolation(__('A PDF can hold up to :max rows and this report has :count. Choose fewer days, or use CSV or Excel.', ['max' => number_format(self::PDF_ROWS), 'count' => number_format($count)]));
        }

        $options = new Options(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'tempDir' => sys_get_temp_dir()]);
        $pdf = new Dompdf($options);
        $pdf->setPaper('A4', 'landscape');
        $pdf->loadHtml(view('tenant.reports.pdf', [
            'company' => $this->context->tenantOrFail(), 'report' => $report, 'filters' => $filters, 'rows' => $report->rows($filters), 'summary' => $report->summary($filters),
        ])->render());
        $pdf->render();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
        $pdf->getCanvas()->page_text(770, 565, '{PAGE_NUM} / {PAGE_COUNT}', $font, 7);
        file_put_contents($path, $pdf->output());

        return $count;
    }
}
