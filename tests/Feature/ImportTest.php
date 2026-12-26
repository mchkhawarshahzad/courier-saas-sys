<?php

namespace Tests\Feature;

use App\Modules\Billing\Models\TenantFeatureOverride;
use App\Modules\Branches\Models\Branch;
use App\Modules\Shipments\Import\ImportStep;
use App\Modules\Shipments\Import\ShipmentImporter;
use App\Modules\Shipments\Models\Import;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\Operations;
use Tests\TestCase;

class ImportTest extends TestCase
{
    use Operations, RefreshDatabase;

    private const HEAD = 'receiver_name,receiver_phone,receiver_address,receiver_city,service,weight_kg,cod_amount';

    private Tenant $tenant;

    private Branch $lahore;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['queue.default' => 'sync']);
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->lahore = $this->branch($this->tenant, 'LHE');
        $this->rates($this->tenant);
        $this->signIn($this->tenant, $this->owner($this->tenant));
    }

    private function upload(string|UploadedFile $file, array $more = [])
    {
        $file = is_string($file) ? UploadedFile::fake()->createWithContent('orders.csv', $file) : $file;
        $merchant = $this->merchant($this->tenant);

        return $this->call_('post', $this->url($this->tenant, '/app/imports'), ['file' => $file, 'origin_branch' => $this->lahore->ulid, 'merchant' => $merchant->ulid, ...$more]);
    }

    private function import(): Import
    {
        return $this->in($this->tenant, fn () => Import::query()->latest('id')->firstOrFail());
    }

    private function confirm(Import $import)
    {
        return $this->call_('post', $this->url($this->tenant, "/app/imports/{$import->ulid}/confirm"));
    }

    public function test_good_rows_are_booked_and_bad_rows_explained(): void
    {
        $this->upload(self::HEAD."\nAli,+92 300 1111111,1 Road,Karachi,STD,1.5,500\nBad,+92 300 1111111,1 Road,Karachi,NOPE,1.5,\nWorse,x,,Karachi,STD,-1,abc\n=2+5,+92 300 1111111,1 Road,,STD,1,\nNoor,+92 300 2222222,2 Road,Lahore,STD,0.4,\n")->assertRedirect();
        $import = $this->import();
        $this->assertSame(['ready', 5, 3, 0], [$import->status, $import->total_rows, $import->invalid_rows, $import->booked_rows]);
        $this->assertSame(0, $this->in($this->tenant, fn () => Shipment::query()->count())); // nothing before the confirmation
        $page = $this->url($this->tenant, "/app/imports/{$import->ulid}");
        $this->call_('get', $page)->assertOk()->assertSee('Unknown service code.')->assertSee('Row 4')->assertSee('Book 2 shipments');
        $errors = $this->call_('get', "{$page}/errors")->assertOk()->streamedContent();
        $this->assertSame(4, substr_count(trim($errors), "\n") + 1);
        $this->assertStringContainsString("'=2+5", $errors); // not a formula when opened again
        $this->confirm($import)->assertRedirect($page);
        $this->assertSame(['done', 2], [$this->import()->status, $this->import()->booked_rows]);
        $this->assertSame(['Ali', 'Noor'], $this->in($this->tenant, fn () => Shipment::query()->orderBy('id')->pluck('receiver_name')->all()));
        $this->assertSame('Juniper Home', $this->in($this->tenant, fn () => Shipment::query()->value('sender_company')));
        $this->confirm($import)->assertSessionHas('error');
    }

    public function test_the_same_file_needs_a_deliberate_second_time(): void
    {
        $csv = self::HEAD."\nAli,+92 300 1111111,1 Road,Karachi,STD,1.5,500\n";
        $this->upload($csv)->assertRedirect();
        $this->upload($csv)->assertSessionHas('error');
        $this->upload($csv, ['again' => '1'])->assertSessionMissing('error');
        $this->assertSame(2, $this->in($this->tenant, fn () => Import::query()->count()));
    }

    public function test_a_retry_after_a_crash_books_nothing_twice(): void
    {
        $this->upload(self::HEAD."\nAli,+92 300 1111111,1 Road,Karachi,STD,1.5,500\nNoor,+92 300 2222222,2 Road,Lahore,STD,0.4,\n");
        $import = $this->import();
        $this->confirm($import);
        // As if the worker had died after booking and before marking the rows.
        $this->in($this->tenant, function () use ($import) {
            $import->rows()->update(['status' => 'valid', 'shipment_id' => null]);
            Import::query()->whereKey($import->id)->update(['status' => 'booking', 'booked_rows' => 0]);
            app(ShipmentImporter::class)->book($import->fresh());
            (new ImportStep($import->id, 'read'))->handle(app(ShipmentImporter::class)); // delivered late
        });
        $this->assertSame(2, $this->in($this->tenant, fn () => Shipment::query()->count()));
        $this->assertSame(['done', 2], [$this->import()->status, $this->import()->booked_rows]);
    }

    public function test_the_plan_limit_stops_an_import_and_it_can_continue(): void
    {
        $this->upload(self::HEAD."\n".implode("\n", array_map(fn ($i) => "P{$i},+92 300 1111111,1 Road,Karachi,STD,1,", range(1, 5))));
        $override = $this->context()->runAsPlatform(fn () => TenantFeatureOverride::query()->create(['tenant_id' => $this->tenant->id, 'feature_key' => 'monthly_shipments', 'value' => 3, 'reason' => 'Test']));
        $this->confirm($this->import());
        $this->assertSame(['stopped', 3], [$this->import()->status, $this->import()->booked_rows]);
        $this->context()->runAsPlatform(fn () => $override->update(['value' => 10]));
        $this->confirm($this->import());
        $this->assertSame(['done', 5], [$this->import()->status, $this->import()->booked_rows]);
        $this->assertSame(['P1', 'P2', 'P3', 'P4', 'P5'], $this->in($this->tenant, fn () => Shipment::query()->orderBy('id')->pluck('receiver_name')->all()));
    }

    public function test_excel_files_and_other_csv_kinds_are_read(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['Receiver Name', 'Receiver Phone', 'Receiver Address', 'Receiver City', 'Service', 'Piece list', 'Pickup date']));
        $writer->addRow(new Row([...Row::fromValues(['Zoë Müller', 923001234567, '1 Road', 'Karachi', 'Standard', '2.5x30x20x10; 1.2'])->getCells(), Cell::fromValue(new \DateTimeImmutable('+3 days'), (new Style)->setFormat('yyyy-mm-dd'))]));
        $writer->close();
        $this->upload(new UploadedFile($path, 'orders.xlsx', null, null, true))->assertSessionHasNoErrors();
        $this->assertSame([], $this->in($this->tenant, fn () => $this->import()->rows()->pluck('errors')->filter()->flatten()->all()));
        $this->confirm($this->import());
        $s = $this->in($this->tenant, fn () => Shipment::query()->with('pieces')->firstOrFail());
        $this->assertSame(['Zoë Müller', '923001234567', 2, '3.700'], [$s->receiver_name, $s->receiver_phone, $s->piece_count, $s->actual_weight]);
        unlink($path);

        // Old Excel: semicolons and the Windows character set.
        $this->upload(mb_convert_encoding(str_replace(',', ';', self::HEAD)."\nJosé;+92 300 1111111;1 Road;Karachi;STD;1.5;\n", 'Windows-1252', 'UTF-8'))->assertSessionHasNoErrors();
        $this->confirm($this->import());
        $this->assertSame('José', $this->in($this->tenant, fn () => Shipment::query()->latest('id')->value('receiver_name')));
    }

    public function test_unusable_files_are_refused_with_a_reason(): void
    {
        $this->upload(UploadedFile::fake()->create('orders.pdf', 3))->assertSessionHasErrors('file');
        $this->upload("name,phone\nAli,1\n");
        $this->assertSame('failed', $this->import()->status);
        $this->assertStringContainsString('receiver_name', $this->import()->failure);
        $this->upload(self::HEAD."\n");
        $this->assertSame('The file has no rows under its headings.', $this->import()->failure);
        $this->call_('get', $this->url($this->tenant, '/app/imports/template'))->assertOk()->assertDownload('shipments.csv');
    }
}
