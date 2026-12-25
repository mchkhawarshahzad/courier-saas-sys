<?php

namespace App\Modules\RiderApp;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\RiderApp\Models\RiderUpload;
use App\Modules\Riders\Models\Rider;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Files come first, one by one, so a broken connection never costs more than one of them. */
class Uploads
{
    /** Days that a file waits for its delivery. */
    public const KEEP_DAYS = 14;

    public function __construct(private readonly TenantStorage $storage) {}

    public function keep(Rider $rider, string $uuid, string $kind, UploadedFile $file): void
    {
        $known = fn () => RiderUpload::query()->where('uuid', $uuid)->exists();

        if ($known()) {
            return;
        }

        $path = null;

        try {
            DB::transaction(function () use ($rider, $uuid, $kind, $file, &$path) {
                $stored = $this->storage->store($file, 'proofs');
                $path = $stored->path;
                RiderUpload::create(['rider_id' => $rider->id, 'uuid' => $uuid, 'kind' => $kind, 'file_id' => $stored->id]);
            });
        } catch (UniqueConstraintViolationException) {
            // The same file arrived twice at the same moment.
            $this->storage->discard((string) $path);
        }
    }

    /**
     * The files an action names, ready for DeliveryRecorder.
     *
     * @param  array<string, string>  $wanted  signature, photo => uuid
     * @return array<string, StoredFile>|null null when one has not arrived
     */
    public function find(Rider $rider, array $wanted): ?array
    {
        $found = RiderUpload::query()->with('file')->where('rider_id', $rider->id)->whereIn('uuid', $wanted)->get()->keyBy('uuid');
        $files = [];

        foreach ($wanted as $kind => $uuid) {
            $upload = $found->get($uuid);

            if ($upload === null) {
                return null;
            }

            if ($upload->kind !== $kind || $upload->used_at !== null) {
                throw new DomainRuleViolation(__('This file already belongs to another delivery.'));
            }

            $files[$kind] = $upload->file;
        }

        return $files;
    }

    /** @param  array<string, string>  $wanted */
    public function used(Rider $rider, array $wanted): void
    {
        RiderUpload::query()->where('rider_id', $rider->id)->whereIn('uuid', $wanted)->update(['used_at' => now()]);
    }
}
