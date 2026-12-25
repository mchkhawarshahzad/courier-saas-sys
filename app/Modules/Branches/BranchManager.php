<?php

namespace App\Modules\Branches;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Billing\Entitlements;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class BranchManager
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly Entitlements $entitlements,
        private readonly BranchAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $coverage
     */
    public function create(User $actor, array $data, array $coverage): Branch
    {
        return DB::transaction(function () use ($actor, $data, $coverage) {
            $this->entitlements->reserveBranch($this->context->tenantOrFail());
            $this->assertParent($actor, null, $data['parent_id'] ?? null);
            $branch = Branch::create($data);
            $branch->coverage()->createMany($coverage);
            $this->audit->record('branch.created', "Created the branch {$branch->title()}", $branch);

            return $branch;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $coverage
     */
    public function update(User $actor, Branch $branch, array $data, array $coverage): void
    {
        DB::transaction(function () use ($actor, $branch, $data, $coverage) {
            $this->context->tenantOrFail()->newQuery()->whereKey($this->context->idOrFail())->lockForUpdate()->first();

            if (($data['parent_id'] ?? null) !== $branch->parent_id) {
                $this->assertParent($actor, $branch, $data['parent_id'] ?? null);
            }

            $branch->fill($data)->save();
            $this->audit->recordChanges('branch.updated', "Updated the branch {$branch->title()}", $branch);
            $branch->coverage()->delete();
            $branch->coverage()->createMany($coverage);
        });
    }

    public function setActive(Branch $branch, bool $active): void
    {
        DB::transaction(function () use ($branch, $active) {
            if ($active) {
                $this->entitlements->reserveBranch($this->context->tenantOrFail());
            }

            $branch = Branch::query()->lockForUpdate()->findOrFail($branch->id);

            if ($branch->is_active === $active) {
                return;
            }

            $open = $active ? 0 : Shipment::query()->whereNull('closed_at')
                ->where(fn ($q) => $q->where('current_branch_id', $branch->id)->orWhere('destination_branch_id', $branch->id))->count();

            if ($open > 0) {
                throw new DomainRuleViolation(__('This branch still has :count open shipments. Finish or redirect them first.', ['count' => $open]));
            }

            $branch->update(['is_active' => $active]);
            $this->audit->record($active ? 'branch.opened' : 'branch.closed', ($active ? 'Reopened' : 'Closed')." the branch {$branch->title()}", $branch);
        });
    }

    private function assertParent(User $actor, ?Branch $branch, ?int $parentId): void
    {
        if ($parentId === null) {
            return;
        }

        if ($branch && ($parentId === $branch->id || in_array($parentId, $this->access->below([$branch->id]), true))) {
            throw new DomainRuleViolation(__('A branch cannot report to itself or to a branch below it.'));
        }

        if (! $this->access->sees($actor, $parentId)) {
            throw new DomainRuleViolation(__('You can only place a branch under one you work with yourself.'));
        }
    }
}
