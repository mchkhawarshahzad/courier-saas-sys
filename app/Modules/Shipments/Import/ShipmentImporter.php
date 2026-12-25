<?php

namespace App\Modules\Shipments\Import;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Billing\Entitlements;
use App\Modules\Billing\Exceptions\LimitReached;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Address;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\Booker;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\Models\Import;
use App\Modules\Shipments\Models\ImportRow;
use App\Modules\Shipments\ShipmentBooker;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Ramsey\Uuid\Uuid;

/**
 * Upload, read, check, confirm, book. Each step after the upload is a short
 * queue job that handles the next rows and queues itself again, so a worker can
 * stop at any point and a retry carries on where it left off.
 */
class ShipmentImporter
{
    public const CHECK_ROWS = 1000;

    public const BOOK_ROWS = 500;

    public function __construct(
        private readonly TenantStorage $storage,
        private readonly TenantContext $context,
        private readonly Entitlements $entitlements,
        private readonly ShipmentBooker $booker,
        private readonly AuditLogger $audit,
    ) {}

    public function upload(User $user, UploadedFile $file, Branch $origin, ?Merchant $merchant, bool $again, ?Address $place = null): Import
    {
        $checksum = (string) hash_file('sha256', $file->path());

        return DB::transaction(function () use ($user, $file, $origin, $merchant, $again, $checksum, $place) {
            $portal = ! Booker::of($user)->isStaff();
            $this->context->tenantOrFail()->newQuery()->whereKey($this->context->idOrFail())->lockForUpdate()->first();
            $earlier = Import::query()->where('checksum', $checksum)->where('from_portal', $portal)->when($portal, fn ($q) => $q->where('merchant_id', $user->merchant_id))->whereNotIn('status', ['failed', 'discarded'])->latest('id')->first();

            if ($earlier && ! $again) {
                throw new DomainRuleViolation(__('This exact file was already uploaded on :date. Tick "Import it again" if you mean to book it twice.', ['date' => $earlier->created_at->setTimezone($this->context->tenantOrFail()->timezone)->format('j M Y, H:i')]));
            }

            $import = Import::create([
                'stored_file_id' => $this->storage->store($file, 'imports')->id, 'checksum' => $checksum, 'status' => 'reading',
                'origin_branch_id' => $origin->id, 'merchant_id' => $merchant?->id, 'user_id' => $user->id, 'address_id' => $place?->id, 'from_portal' => $portal,
            ]);
            ImportStep::dispatch($import->id, 'read')->afterCommit();

            return $import;
        });
    }

    public function read(Import $import): void
    {
        $path = $this->storage->toTemporaryFile($import->file);

        try {
            $isExcel = str_ends_with(strtolower($import->file->path), '.xlsx');
            $batch = [];
            $save = function () use (&$batch) {
                DB::table('import_rows')->insertOrIgnore($batch); // A retry meets its own earlier rows.
                $batch = [];
            };

            foreach (ImportFile::rows($path, $isExcel, $import->merchant_id !== null) as $number => $values) {
                $batch[] = ['tenant_id' => $import->tenant_id, 'import_id' => $import->id, 'row_no' => $number, 'status' => 'new', 'payload' => json_encode($values, JSON_THROW_ON_ERROR)];

                if (count($batch) === 1000) {
                    $save();
                }
            }

            $save();
            $import->update(['status' => 'checking', 'total_rows' => $import->rows()->count()]);
            ImportStep::dispatch($import->id, 'check');
        } catch (DomainRuleViolation $e) {
            $import->rows()->delete();
            $import->update(['status' => 'failed', 'failure' => $e->getMessage(), 'finished_at' => now()]);
        } finally {
            unlink($path);
        }
    }

    public function check(Import $import): void
    {
        $catalogue = app(BookingCatalogue::class);
        $rows = $import->rows()->where('status', 'new')->limit(self::CHECK_ROWS)->get();
        $valid = [];

        foreach ($rows as $row) {
            [$input, $errors] = $this->examine($row->payload, $import, $catalogue);

            if ($errors === []) {
                $valid[] = $row->id;
            } else {
                $row->update(['status' => 'invalid', 'errors' => $errors]);
            }
        }

        ImportRow::query()->whereIn('id', $valid)->update(['status' => 'valid']);

        if ($rows->count() === self::CHECK_ROWS) {
            ImportStep::dispatch($import->id, 'check');

            return;
        }

        $import->update(['status' => 'ready', 'invalid_rows' => $import->rows()->where('status', 'invalid')->count()]);
    }

    public function confirm(Import $import): void
    {
        DB::transaction(function () use ($import) {
            $locked = Import::query()->lockForUpdate()->findOrFail($import->id);

            if (! in_array($locked->status, ['ready', 'stopped'], true) || $locked->rows()->where('status', 'valid')->doesntExist()) {
                throw new DomainRuleViolation(__('There are no checked rows waiting to be booked.'));
            }

            $locked->update(['status' => 'booking', 'failure' => null, 'finished_at' => null]);
            $this->audit->record('import.confirmed', "Started booking the import {$locked->file->original_name}", $locked);
            ImportStep::dispatch($locked->id, 'book')->afterCommit();
        });
    }

    public function discard(Import $import): void
    {
        DB::transaction(function () use ($import) {
            $locked = Import::query()->lockForUpdate()->findOrFail($import->id);

            if ($locked->status !== 'ready') {
                throw new DomainRuleViolation(__('Only an import that has not been booked can be discarded.'));
            }

            $locked->update(['status' => 'discarded', 'finished_at' => now()]);
        });
    }

    /** Books the next rows in one transaction: either they are booked and marked, or neither. */
    public function book(Import $import): void
    {
        DB::transaction(function () use ($import) {
            $import = Import::query()->lockForUpdate()->findOrFail($import->id);

            if ($import->status !== 'booking') {
                return;
            }

            $rows = $import->rows()->where('status', 'valid')->limit(self::BOOK_ROWS)->get();

            if ($rows->isEmpty()) {
                $import->update(['status' => 'done', 'finished_at' => now(), 'invalid_rows' => $import->rows()->where('status', 'invalid')->count()]);
                $this->audit->record('import.finished', "Booked {$import->booked_rows} shipments from {$import->file->original_name}", $import, actor: $import->user);

                return;
            }

            $catalogue = app(BookingCatalogue::class);
            $prepared = $byOperation = [];

            foreach ($rows as $row) {
                // Checked again: a rate or service may have changed since the upload.
                [$booking, $errors] = $this->examine($row->payload, $import, $catalogue);

                if ($errors !== []) {
                    $row->update(['status' => 'invalid', 'errors' => $errors]);

                    continue;
                }

                $operation = Uuid::uuid5(Uuid::NAMESPACE_URL, "import:{$import->ulid}:{$row->row_no}")->toString();
                $prepared[$operation] = $booking;
                $byOperation[$operation] = $row->id;
            }

            try {
                $this->bookAndMark($prepared, $byOperation, $import, $catalogue);
            } catch (LimitReached $e) {
                // Use what is left of the month's allowance, then stop with a clear reason.
                $tenant = $catalogue->tenant;
                $left = max(0, (int) $this->entitlements->value($tenant, 'monthly_shipments') - (int) $this->entitlements->usage($tenant, 'monthly_shipments'));

                if ($left > 0 && $left < count($prepared)) {
                    $this->bookAndMark(array_slice($prepared, 0, $left, true), $byOperation, $import, $catalogue);
                }

                $import->update(['status' => 'stopped', 'failure' => $e->getMessage()]);

                return;
            }

            ImportStep::dispatch($import->id, 'book')->afterCommit();
        });
    }

    /**
     * @param  array<string, mixed>  $prepared
     * @param  array<string, int>  $rowIds
     */
    private function bookAndMark(array $prepared, array $rowIds, Import $import, BookingCatalogue $catalogue): void
    {
        if ($prepared === []) {
            return;
        }

        $booked = $this->booker->persist($prepared, $import->user, 'import', $catalogue);
        $cases = $bindings = [];

        foreach ($booked as $operation => $shipment) {
            $cases[] = 'WHEN ? THEN ?';
            array_push($bindings, $rowIds[$operation], $shipment->id);
        }

        $ids = array_values(array_intersect_key($rowIds, $booked));
        DB::update('UPDATE import_rows SET status = \'booked\', shipment_id = CASE id '.implode(' ', $cases).' END WHERE tenant_id = ? AND id IN ('.implode(',', array_fill(0, count($ids), '?')).')', [...$bindings, $import->tenant_id, ...$ids]);
        $import->increment('booked_rows', count($booked));
    }

    /**
     * @param  array<string, string>  $values
     * @return array{array<string, mixed>|null, list<string>} the prepared booking, or what is wrong with the row
     */
    private function examine(array $values, Import $import, BookingCatalogue $catalogue): array
    {
        $input = ImportColumns::toInput($values, $import, $import->merchant, $catalogue);
        $errors = [];

        foreach (['service' => __('Unknown service code.'), 'category' => __('Unknown parcel category.'), 'destination_branch' => __('Unknown branch code.')] as $key => $message) {
            if ($input[$key] === 'unknown') {
                $errors[] = $message;
                $input[$key] = $key === 'service' ? str_repeat('0', 26) : null;
            }
        }

        $validator = Validator::make($input, BookingRules::rules(), BookingRules::messages(), BookingRules::names());

        if ($validator->fails()) {
            return [null, array_values(array_unique([...$errors, ...$validator->errors()->all()]))];
        }

        if ($errors !== []) {
            return [null, $errors];
        }

        try {
            return [$this->booker->prepare($input, $import->user, $catalogue), []];
        } catch (DomainRuleViolation $e) {
            return [null, [$e->getMessage()]];
        }
    }
}
