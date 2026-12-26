<?php

namespace App\Modules\Merchants;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\MerchantDocument;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Papers that prove who a merchant is. */
class MerchantDocuments
{
    private const MAX = 20;

    public function __construct(private readonly TenantStorage $storage, private readonly AuditLogger $audit) {}

    public function upload(User $user, string $type, UploadedFile $file): MerchantDocument
    {
        return DB::transaction(function () use ($user, $type, $file) {
            Merchant::query()->whereKey($user->merchant_id)->lockForUpdate()->first();

            if (MerchantDocument::query()->where('merchant_id', $user->merchant_id)->count() >= self::MAX) {
                throw new DomainRuleViolation(__('You have sent :max documents already. Remove one first.', ['max' => self::MAX]));
            }

            $document = MerchantDocument::create(['merchant_id' => $user->merchant_id, 'type' => $type, 'stored_file_id' => $this->storage->store($file, 'merchant-documents')->id, 'uploaded_by' => $user->id]);
            $this->audit->record('merchant.document_uploaded', "Uploaded the document {$file->getClientOriginalName()}", $document);

            return $document;
        });
    }

    public function review(User $actor, MerchantDocument $document, bool $accepted, ?string $note): void
    {
        DB::transaction(function () use ($actor, $document, $accepted, $note) {
            $document->update(['status' => $accepted ? 'accepted' : 'rejected', 'note' => $note, 'reviewed_by' => $actor->id, 'reviewed_at' => now()]);
            $this->audit->record('merchant.document_reviewed', ($accepted ? 'Accepted' : 'Did not accept').' a merchant document', $document, [], ['type' => $document->type, 'note' => $note]);
        });
    }

    public function remove(MerchantDocument $document): void
    {
        DB::transaction(function () use ($document) {
            $file = $document->file()->first();
            $document->delete();
            $this->storage->delete($file);
        });
    }
}
