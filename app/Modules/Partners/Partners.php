<?php

namespace App\Modules\Partners;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Ledger;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\CommissionEntry;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerAgreement;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Franchises and delivery partners, their branches and their agreements. */
class Partners
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantStorage $storage, private readonly Ledger $ledger) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $branches  ulids; only a franchise has any
     */
    public function save(Partner $partner, array $data, array $branches): Partner
    {
        return DB::transaction(function () use ($partner, $data, $branches) {
            $new = ! $partner->exists;
            $before = $new ? [] : [...$partner->only(array_keys($data)), 'branches' => $partner->branches()->pluck('code')->all()];
            $oldOwner = $partner->owner_id;
            $partner->fill($data)->save();
            $chosen = $partner->kind === 'franchise' ? Branch::query()->whereIn('ulid', $branches)->lockForUpdate()->get() : Branch::query()->whereRaw('0 = 1')->get();

            if ($taken = $chosen->first(fn (Branch $b) => $b->partner_id !== null && $b->partner_id !== $partner->id)) {
                throw new DomainRuleViolation(__(':branch belongs to another franchise.', ['branch' => $taken->title()]));
            }

            $gone = $partner->branches()->whereNotIn('id', $chosen->modelKeys())->pluck('id')->all();
            Branch::query()->whereKey($gone)->update(['partner_id' => null]);
            Branch::query()->whereKey($chosen->modelKeys())->update(['partner_id' => $partner->id]);
            $this->access($partner, $chosen->modelKeys(), $gone, $oldOwner);
            $this->audit->record($new ? 'partner.created' : 'partner.updated', ($new ? 'Added partner ' : 'Changed partner ').$partner->name, $partner, $before, [...$data, 'branches' => $chosen->pluck('code')->all()]);

            return $partner;
        });
    }

    /**
     * The owner of a franchise works with its branches, and loses them when they leave it.
     *
     * @param  list<int>  $has
     * @param  list<int>  $gone
     */
    private function access(Partner $partner, array $has, array $gone, ?int $oldOwner): void
    {
        $rows = fn () => DB::table('branch_user')->where('tenant_id', $partner->tenant_id);

        if ($oldOwner !== null) {
            $rows()->where('user_id', $oldOwner)->whereIn('branch_id', $oldOwner === $partner->owner_id ? $gone : [...$gone, ...$has])->delete();
        }

        if ($partner->owner_id !== null) {
            $rows()->insertOrIgnore(array_map(fn (int $id) => ['tenant_id' => $partner->tenant_id, 'branch_id' => $id, 'user_id' => $partner->owner_id, 'scope' => 'branch'], $has));
        }
    }

    /**
     * @param  array{number: string, starts_on: string, ends_on: ?string, note: ?string}  $data
     * @param  list<array{event: string, service_type_id: ?int, type: string, value: string}>  $rules
     */
    public function agree(User $actor, Partner $partner, array $data, array $rules, ?UploadedFile $file): PartnerAgreement
    {
        return DB::transaction(function () use ($actor, $partner, $data, $rules, $file) {
            Partner::query()->lockForUpdate()->findOrFail($partner->id);
            $this->assertFree($partner->agreements(), $data['starts_on'], $data['ends_on'], $data['number']);
            $agreement = $partner->agreements()->create([...$data, 'created_by' => $actor->id, 'stored_file_id' => $file ? $this->storage->store($file, 'documents')->id : null]);
            $agreement->rules()->createMany($rules);
            $this->audit->record('partner.agreed', "Added agreement {$agreement->number} with {$partner->name}", $partner, [], [...$data, 'rules' => $rules]);

            return $agreement;
        });
    }

    /** An agreement that has earned money is never changed, only ended; another one follows it. */
    public function end(PartnerAgreement $agreement, string $day): void
    {
        DB::transaction(function () use ($agreement, $day) {
            Partner::query()->lockForUpdate()->findOrFail($agreement->partner_id);
            $today = $this->ledger->today();

            if ($agreement->state($today) === 'ended') {
                throw new DomainRuleViolation(__('This agreement has ended.'));
            }

            if ($day < $agreement->starts_on->toDateString() || $day < $today) {
                throw new DomainRuleViolation(__('The last day must be today or later, and not before the agreement starts.'));
            }

            $this->assertFree($agreement->partner->agreements()->whereKeyNot($agreement->id), $agreement->starts_on->toDateString(), $day);
            $before = $agreement->ends_on?->toDateString();
            $agreement->update(['ends_on' => $day]);
            $this->audit->record('partner.agreement_ended', "Agreement {$agreement->number} ends", $agreement->partner, ['ends_on' => $before], ['ends_on' => $day]);
        });
    }

    /** One that never earned anything can go, for example when it was typed in wrongly. */
    public function remove(PartnerAgreement $agreement): void
    {
        DB::transaction(function () use ($agreement) {
            Partner::query()->lockForUpdate()->findOrFail($agreement->partner_id);

            if (CommissionEntry::query()->whereIn('rule_id', $agreement->rules()->select('id'))->exists()) {
                throw new DomainRuleViolation(__('Commissions were earned under this agreement. End it instead.'));
            }

            $this->audit->record('partner.agreement_removed', "Removed agreement {$agreement->number}", $agreement->partner, $agreement->only('number', 'note'), []);
            $file = $agreement->file;
            $agreement->delete();
            $file && $this->storage->delete($file);
        });
    }

    /** @param  HasMany<PartnerAgreement, Partner>  $others */
    private function assertFree($others, string $from, ?string $to, ?string $number = null): void
    {
        if ($number !== null && (clone $others)->where('number', $number)->exists()) {
            throw new DomainRuleViolation(__('There is an agreement with this number already.'));
        }

        $clash = $others->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from))->when($to !== null, fn ($q) => $q->whereDate('starts_on', '<=', $to))->first();

        if ($clash) {
            throw new DomainRuleViolation(__('Agreement :number is in force on some of these days. End it first.', ['number' => $clash->number]));
        }
    }
}
