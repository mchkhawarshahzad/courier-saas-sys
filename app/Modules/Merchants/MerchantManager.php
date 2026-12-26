<?php

namespace App\Modules\Merchants;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Billing\Entitlements;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Enums\MerchantStatus;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Notifications\MerchantDecision;
use App\Modules\Shipments\TrackingNumbers;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class MerchantManager
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly Entitlements $entitlements,
        private readonly TrackingNumbers $numbers,
        private readonly AuditLogger $audit,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function create(User $actor, array $data): Merchant
    {
        return DB::transaction(function () use ($actor, $data) {
            $merchant = $this->add($data);
            $this->audit->record('merchant.created', "Added the merchant {$merchant->business_name}", $merchant);

            // Someone who may approve merchants has already decided by adding one.
            if ($actor->hasPermission('merchants.approve')) {
                $this->decide($actor, $merchant, MerchantStatus::Active, null);
            }

            return $merchant;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function add(array $data): Merchant
    {
        return Merchant::create([...$data, 'code' => 'M'.str_pad((string) $this->numbers->reserve('merchant', 1), 5, '0', STR_PAD_LEFT)]);
    }

    /** @param  array<string, mixed>  $data */
    public function update(Merchant $merchant, array $data): void
    {
        $merchant->fill($data)->save();
        $this->audit->recordChanges('merchant.updated', "Updated the merchant {$merchant->business_name}", $merchant);
    }

    public function decide(User $actor, Merchant $merchant, MerchantStatus $to, ?string $reason): void
    {
        DB::transaction(function () use ($actor, $merchant, $to, $reason) {
            // A merchant takes a place in the plan when it is approved, and keeps it while suspended.
            if ($to === MerchantStatus::Active && Merchant::query()->whereKey($merchant->id)->value('status') !== MerchantStatus::Suspended) {
                $this->entitlements->reserveMerchant($this->context->tenantOrFail());
            }

            $locked = Merchant::query()->lockForUpdate()->findOrFail($merchant->id);

            if (! in_array($to, $locked->status->next(), true)) {
                throw new DomainRuleViolation(__('This merchant has changed in the meantime. Check it and try again.'));
            }

            $from = $locked->status;
            $locked->update(['status' => $to, 'status_reason' => $reason, 'decided_by' => $actor->id, 'decided_at' => now()]);
            $this->audit->record("merchant.{$to->value}", ucfirst($to === MerchantStatus::Active ? 'approved' : $to->value)." the merchant {$locked->business_name}", $locked, ['status' => $from->value], ['status' => $to->value, 'reason' => $reason]);
            User::query()->where('type', UserType::Merchant)->where('merchant_id', $locked->id)->where('is_active', true)->whereNotNull('password')->get()
                ->each(fn (User $user) => $user->notify(new MerchantDecision($to, $reason)));
            $merchant->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
