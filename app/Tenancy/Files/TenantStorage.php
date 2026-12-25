<?php

namespace App\Tenancy\Files;

use App\Modules\Billing\Entitlements;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The only way tenant files are written or read. Paths are generated here, stay
 * inside tenants/{ulid}/, and every file counts toward the storage limit.
 */
class TenantStorage
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly Entitlements $entitlements,
    ) {}

    public function store(UploadedFile $file, string $kind): StoredFile
    {
        if (! preg_match('/^[a-z0-9-]+$/', $kind)) {
            throw new InvalidArgumentException("Invalid file kind [{$kind}].");
        }

        return DB::transaction(function () use ($file, $kind) {
            $tenant = $this->context->tenantOrFail();
            $this->entitlements->reserveStorage($tenant, (int) $file->getSize());

            $path = "tenants/{$tenant->ulid}/{$kind}/".Str::ulid().'.'.$file->extension();
            $this->disk()->putFileAs(dirname($path), $file, basename($path));

            return StoredFile::create([
                'kind' => $kind,
                'path' => $path,
                'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(),
            ]);
        });
    }

    public function response(StoredFile $file): StreamedResponse
    {
        $this->assertOwned($file);

        return $this->disk()->response($file->path, null, ['Content-Type' => $file->mime_type]);
    }

    public function delete(StoredFile $file): void
    {
        $this->assertOwned($file);
        $file->delete();
        DB::afterCommit(fn () => $this->disk()->delete($file->path));
    }

    private function assertOwned(StoredFile $file): void
    {
        $prefix = "tenants/{$this->context->tenantOrFail()->ulid}/";

        if (! str_starts_with($file->path, $prefix) || str_contains($file->path, '..')) {
            throw new InvalidArgumentException('File path is outside the current tenant.');
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk(config('tenancy.disk'));
    }
}
