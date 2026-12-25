<?php

namespace App\Tenancy\Files;

use App\Modules\Billing\Entitlements;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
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
        return $this->keep($file, $file->extension(), $kind, $file->getClientOriginalName(), (string) $file->getMimeType());
    }

    /** Keeps a file the system made, such as a report. The original stays with the caller. */
    public function storeGenerated(string $path, string $extension, string $kind, string $name, string $mime): StoredFile
    {
        return $this->keep(new File($path), $extension, $kind, $name, $mime);
    }

    private function keep(File|UploadedFile $file, string $extension, string $kind, string $name, string $mime): StoredFile
    {
        if (! preg_match('/^[a-z0-9-]+$/', $kind)) {
            throw new InvalidArgumentException("Invalid file kind [{$kind}].");
        }

        return DB::transaction(function () use ($file, $extension, $kind, $name, $mime) {
            $tenant = $this->context->tenantOrFail();
            $this->entitlements->reserveStorage($tenant, (int) $file->getSize());
            $path = "tenants/{$tenant->ulid}/{$kind}/".Str::ulid().'.'.$extension;
            $this->disk()->putFileAs(dirname($path), $file, basename($path));

            return StoredFile::create([
                'kind' => $kind,
                'path' => $path,
                'original_name' => mb_substr($name, 0, 255),
                'mime_type' => $mime,
                'size' => $file->getSize(),
            ]);
        });
    }

    /** A copy on the local disk, for readers that need a real path. The caller deletes it. */
    public function toTemporaryFile(StoredFile $file): string
    {
        $this->assertOwned($file);
        $path = (string) tempnam(sys_get_temp_dir(), 'courier');
        $stream = $this->disk()->readStream($file->path) ?? throw new RuntimeException("The file [{$file->ulid}] is missing.");
        file_put_contents($path, $stream);

        return $path;
    }

    public function download(StoredFile $file): StreamedResponse
    {
        $this->assertOwned($file);

        return $this->disk()->download($file->path, $file->original_name, ['Content-Type' => $file->mime_type]);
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

    /** Removes a file whose record was never saved. */
    public function discard(string $path): void
    {
        if (str_starts_with($path, "tenants/{$this->context->tenantOrFail()->ulid}/") && ! str_contains($path, '..')) {
            $this->disk()->delete($path);
        }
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
