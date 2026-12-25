<?php

namespace App\Modules\Identity;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Billing\Entitlements;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Notifications\StaffInvitation;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Staff accounts, with the rules that stop anyone from giving away or taking
 * over more rights than they hold.
 */
class StaffManager
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly Entitlements $entitlements,
        private readonly AccountTokens $tokens,
        private readonly BranchAccess $branches,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $details
     * @param  list<string>  $roleUlids
     * @param  array<string, string>  $branches  branch ulid => "branch" or "region"
     */
    public function invite(User $actor, array $details, array $roleUlids, array $branches = []): User
    {
        return DB::transaction(function () use ($actor, $details, $roleUlids, $branches) {
            $roles = $this->assignableRoles($actor, $roleUlids);
            $this->entitlements->reserveStaffSeat($this->context->tenantOrFail());

            $user = User::create($details);
            $user->setRoles($roles);
            $this->branches->assign($actor, $user, $branches);
            $this->audit->record('user.invited', "Invited {$user->name} ({$user->email})", $user, [], ['roles' => $roles->pluck('name')->all()]);
            $this->sendInvitation($user);

            return $user;
        });
    }

    public function resendInvitation(User $actor, User $user): void
    {
        $this->assertMayManage($actor, $user);

        if ($user->hasPassword()) {
            throw new DomainRuleViolation(__(':name has already joined.', ['name' => $user->name]));
        }

        if (! $user->is_active) {
            throw new DomainRuleViolation(__('Reactivate this account before inviting it again.'));
        }

        DB::transaction(function () use ($user) {
            $this->sendInvitation($user);
            $this->audit->record('user.invitation_resent', "Sent {$user->name} a new invitation", $user);
        });
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  list<string>|null  $roleUlids  null leaves roles unchanged
     * @param  array<string, string>|null  $branches  null leaves branches unchanged
     */
    public function update(User $actor, User $user, array $details, ?array $roleUlids, ?array $branches = null): User
    {
        return DB::transaction(function () use ($actor, $user, $details, $roleUlids, $branches) {
            $this->lockCompany();
            $this->assertMayManage($actor, $user);
            $user->fill($details)->save();
            $this->audit->recordChanges('user.updated', "Updated {$user->name}", $user);

            if ($user->wasChanged('email')) {
                $this->tokens->revokeAll($user);
            }

            if ($roleUlids !== null) {
                $this->changeRoles($actor, $user, $roleUlids);
            }

            if ($branches !== null && $this->branches->assign($actor, $user, $branches)) {
                $this->audit->record('user.branches_changed', "Changed the branches of {$user->name}", $user, [], ['branches' => Branch::query()->whereIn('ulid', array_keys($branches))->pluck('code')->all()]);
            }

            return $user;
        });
    }

    public function setActive(User $actor, User $user, bool $active): void
    {
        DB::transaction(function () use ($actor, $user, $active) {
            $this->lockCompany();
            $user->refresh();
            $this->assertMayManage($actor, $user);

            if ($user->is_active === $active) {
                return;
            }

            if ($active) {
                $this->entitlements->reserveStaffSeat($this->context->tenantOrFail());
            } else {
                if ($actor->is($user)) {
                    throw new DomainRuleViolation(__('You cannot deactivate your own account.'));
                }

                $this->assertNotLastOwner($user);
                $this->tokens->revokeAll($user);
            }

            $user->update(['is_active' => $active]);
            $this->audit->record($active ? 'user.activated' : 'user.deactivated', ($active ? 'Reactivated ' : 'Deactivated ').$user->name, $user);
        });
    }

    /** Whether the actor holds every permission the other account has. */
    public function mayManage(User $actor, User $user): bool
    {
        if ($user->type !== UserType::Staff) {
            return false;
        }

        return $user->isOwner() ? $actor->isOwner() : $actor->hasAllPermissions($user->permissionKeys());
    }

    /** @return Collection<int, Role> staff roles this person may hand out */
    public function rolesAssignableBy(User $actor): Collection
    {
        return Role::query()->with('permissions')->where('audience', 'staff')->orderByDesc('is_system')->orderBy('id')->get()
            ->filter(fn (Role $role) => $role->isOwner() ? $actor->isOwner() : $actor->hasAllPermissions($role->permissionKeys()))
            ->values();
    }

    /** @param  list<string>  $roleUlids */
    private function changeRoles(User $actor, User $user, array $roleUlids): void
    {
        $before = $user->roles->pluck('name')->sort()->values()->all();
        $wasOwner = $user->isOwner();
        $roles = $this->assignableRoles($actor, $roleUlids);

        if ($wasOwner && ! $roles->contains(fn (Role $role) => $role->isOwner())) {
            $this->assertNotLastOwner($user);
        }

        $after = $roles->pluck('name')->sort()->values()->all();

        if ($before !== $after) {
            $user->setRoles($roles);
            $this->audit->record('user.roles_changed', "Changed the roles of {$user->name}", $user, ['roles' => $before], ['roles' => $after]);
        }
    }

    /**
     * @param  list<string>  $ulids
     * @return Collection<int, Role>
     */
    private function assignableRoles(User $actor, array $ulids): Collection
    {
        $roles = $this->rolesAssignableBy($actor)->whereIn('ulid', $ulids)->values();

        if ($roles->isEmpty() || $roles->count() !== count(array_unique($ulids))) {
            throw new DomainRuleViolation(__('Choose at least one role, and only roles whose permissions you hold yourself.'));
        }

        return $roles;
    }

    private function assertMayManage(User $actor, User $user): void
    {
        if (! $this->mayManage($actor, $user)) {
            throw new DomainRuleViolation(__('This account has permissions you do not hold, so you cannot change it.'));
        }
    }

    private function assertNotLastOwner(User $user): void
    {
        if (! $user->isOwner()) {
            return;
        }

        $others = User::query()->staff()->where('is_active', true)->whereKeyNot($user->id)
            ->whereNotNull('password')
            ->whereHas('roles', fn ($q) => $q->where('key', Role::OWNER))->exists();

        if (! $others) {
            throw new DomainRuleViolation(__('A company needs at least one active owner. Make someone else an owner first.'));
        }
    }

    private function sendInvitation(User $user): void
    {
        $user->notify(new StaffInvitation($this->tokens->issue($user, AccountTokens::INVITE)));
    }

    private function lockCompany(): void
    {
        $this->context->tenantOrFail()->newQuery()->whereKey($this->context->idOrFail())->lockForUpdate()->first();
    }
}
