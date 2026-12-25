<?php

namespace App\Modules\Shipments\Import;

use App\Modules\Shipments\Models\Import;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** One short step of an import. */
class ImportStep implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 80;

    /** @var list<int> */
    public array $backoff = [5, 30];

    public function __construct(private readonly int $importId, private readonly string $step)
    {
        $this->onQueue('imports');
    }

    public function handle(ShipmentImporter $importer): void
    {
        $import = Import::query()->with(['file', 'user', 'merchant', 'origin', 'address'])->find($this->importId);
        $expected = ['read' => 'reading', 'check' => 'checking', 'book' => 'booking'][$this->step];

        // Problems are written in the language of the person who reads them.
        app()->setLocale($import?->user->preferredLocale() ?? config('app.locale'));

        // A job delivered twice finds the import already past this step.
        if ($import?->status === $expected) {
            match ($this->step) {
                'read' => $importer->read($import),
                'check' => $importer->check($import),
                default => $importer->book($import),
            };
        }
    }

    public function failed(): void
    {
        app(TenantContext::class)->runAsPlatform(function () {
            Import::query()->whereKey($this->importId)->update([
                'status' => $this->step === 'book' ? 'stopped' : 'failed',
                'failure' => __('Something went wrong on our side. Shipments booked so far are listed below; you can continue with the rest.'), 'updated_at' => now(),
            ]);
        });
    }
}
