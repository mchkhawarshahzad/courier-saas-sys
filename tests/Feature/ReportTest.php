<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Reports\Models\ReportExport;
use App\Modules\Reports\ReportCatalogue;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\Operations;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use Operations, RefreshDatabase;

    private Tenant $tenant;

    private Branch $lahore;

    private Branch $karachi;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['queue.default' => 'sync', 'queue.connections.redis-long' => ['driver' => 'sync']]);
        $this->platformReady();
        $this->travelTo('2026-06-01 06:00:00');
        $this->tenant = $this->tenant(plan: 'Business');
        $this->lahore = $this->branch($this->tenant, 'LHE');
        $this->karachi = $this->branch($this->tenant, 'KHI', 'Karachi');
        $this->rates($this->tenant);
        $book = fn (array $change = []) => $this->book($this->tenant, $this->lahore, $change);

        $this->travelTo('2026-06-02 06:00:00');
        $this->deliver($this->tenant, $book(['cod_amount' => '1000.50', 'receiver' => ['name' => '=cmd()', 'city' => '+Karachi'], 'destination_branch' => $this->karachi->ulid]), $this->lahore, $this->karachi);
        $this->move($this->tenant, $book(), 'cancelled');
        $held = $book();
        $this->move($this->tenant, $held, 'on_hold');
        $failed = $book();
        foreach ([['received_origin', $this->lahore], ['sorting', $this->lahore], ['dispatched_origin', null], ['received_destination', $this->karachi], ['out_for_delivery', null], ['delivery_failed', null]] as [$to, $branch]) {
            $this->move($this->tenant, $failed, $to, $branch);
        }
        $this->travelTo('2026-06-10 20:30:00'); // 11 June in Karachi
        $late = $book();
        $this->travelTo('2026-06-20 06:00:00');
        $this->deliver($this->tenant, $late, $this->lahore, $this->karachi);
        $book();
        $this->signIn($this->tenant, $this->owner($this->tenant));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_dashboard_and_the_reports_agree(): void
    {
        $shipping = $this->call_('get', $this->url($this->tenant))->assertOk()->viewData('shipping');
        $report = fn (string $key, string $query = '') => $this->call_('get', $this->url($this->tenant, "/app/reports/{$key}{$query}"))->assertOk();
        $summary = $report('booking')->viewData('summary');

        $this->assertSame(6, $shipping['standing']['total']);
        $this->assertSame(6, array_sum($shipping['standing']['groups']));
        $this->assertSame(['pending' => 1, 'in_transit' => 0, 'out_for_delivery' => 0, 'delivered' => 2, 'failed' => 1, 'returned' => 0, 'held' => 1, 'problem' => 0, 'cancelled' => 1], $shipping['standing']['groups']);
        $this->assertSame($shipping['standing']['total'], $summary['Booked']);
        $this->assertSame(array_values($shipping['standing']['groups']), array_slice(array_values($summary), 3));
        $this->assertSame(6, array_sum(array_column($shipping['series']['booked'], 'value')));
        $this->assertSame(2, array_sum(array_column($shipping['series']['delivered'], 'value')));
        $this->assertSame(1, collect($shipping['series']['booked'])->firstWhere('label', '11 Jun')['value']); // the company's day, not UTC
        $this->assertSame($shipping['alerts']['delayed'], $report('delayed')->viewData('rows')->total());
        $this->assertSame(2, $shipping['alerts']['delayed']);

        // Each counter opens a list with that many shipments.
        foreach ($shipping['standing']['groups'] as $group => $n) {
            $this->assertSame($n, $this->call_('get', $this->url($this->tenant, "/app/shipments?group={$group}&from=2026-05-22&to=2026-06-20"))->viewData('count'), $group);
        }

        $delivery = $report('delivery')->viewData('summary');
        $this->assertSame([2, '50.0%', '100.0%'], [$delivery['Delivered'], $delivery['On time'], $delivery['Delivered at the first attempt']]);
        $rows = collect($report('branches')->viewData('rows')->items())->keyBy('_branch');
        $this->assertSame([6, 0, 2], [$rows[$this->lahore->ulid]['booked'], $rows[$this->lahore->ulid]['delivered'], $rows[$this->karachi->ulid]['delivered']]);
        $this->assertSame(1, $rows[$this->karachi->ulid]['failed']);
        $this->assertSame(4, $report('booking', '?from=2026-06-02&to=2026-06-02')->viewData('rows')->total());
        $this->call_('get', $this->url($this->tenant, '/app/reports/booking?from=2024-01-01&to=2026-06-02'))->assertSessionHasErrors('to');
    }

    public function test_every_report_opens_and_exports_what_it_shows(): void
    {
        foreach (array_keys(ReportCatalogue::all()) as $key) {
            $shown = $this->call_('get', $this->url($this->tenant, "/app/reports/{$key}"))->assertOk()->viewData('rows');

            foreach (['csv', 'xlsx', 'pdf'] as $format) {
                $this->call_('post', $this->url($this->tenant, "/app/reports/{$key}/export"), ['format' => $format])->assertRedirect();
                $export = $this->in($this->tenant, fn () => ReportExport::query()->with('file')->latest('id')->firstOrFail());
                $this->assertSame(['ready', $shown->total()], [$export->status, $export->row_count], "{$key} {$format} {$export->failure}");
                $path = $this->in($this->tenant, fn () => app(TenantStorage::class)->toTemporaryFile($export->file));

                if ($format === 'pdf') {
                    $this->assertStringStartsWith('%PDF-', (string) file_get_contents($path));
                } else {
                    $rows = $format === 'csv' ? array_map(fn ($l) => str_getcsv($l, escape: ''), array_filter(explode("\n", (string) file_get_contents($path)))) : $this->excel($path);
                    $this->assertCount($shown->total() + 1, $rows, "{$key} {$format}");

                    foreach ($shown->items() as $i => $item) {
                        $first = $item[array_key_first(ReportCatalogue::all()[$key]->columns())];
                        $this->assertStringContainsString(is_string($first) ? mb_substr($first, 0, 8) : '', $rows[$i + 1][0]);
                    }
                }

                unlink($path);
            }
        }
    }

    public function test_exported_text_cannot_run_as_a_formula(): void
    {
        $this->call_('post', $this->url($this->tenant, '/app/reports/booking/export'), ['format' => 'csv']);
        $export = $this->in($this->tenant, fn () => ReportExport::query()->with('file')->firstOrFail());
        $csv = $this->call_('get', $this->url($this->tenant, "/app/reports/exports/{$export->ulid}"))->assertOk()->streamedContent();
        $this->assertStringContainsString("'+Karachi", $csv);
        $this->assertStringContainsString('1000.5000,PKR', $csv);
        // Only the person who asked for it.
        $this->signIn($this->tenant, $this->staff($this->tenant, 'administrator'))->call_('get', $this->url($this->tenant, "/app/reports/exports/{$export->ulid}"))->assertNotFound();
        // And never another company, even with the right address.
        $other = $this->tenant('beta');
        $this->signIn($other, $this->owner($other));
        $this->call_('get', $this->url($other, "/app/reports/exports/{$export->ulid}"))->assertNotFound();
        $this->call_('get', $this->url($other, '/app/reports/booking'))->assertOk()->assertDontSee('=cmd()')->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
        // Gone after a week, file included.
        $this->travel(8)->days();
        $this->artisan('exports:prune')->assertSuccessful();
        $this->assertNull($this->in($this->tenant, fn () => ReportExport::query()->find($export->id)?->file));
        Storage::disk('local')->assertMissing($export->file->path);
    }

    /** @return list<list<mixed>> */
    private function excel(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }

        $reader->close();

        return $rows;
    }
}
