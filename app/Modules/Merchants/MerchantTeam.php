<?php

namespace App\Modules\Merchants;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Identity\AccountTokens;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Notifications\PasswordResetLink;
use App\Modules\Merchants\Models\Address;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Notifications\PortalInvitation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Accounts of the merchant portal. */
class MerchantTeam
{
    public const ADMIN = 'merchant_admin';

    public function __construct(private readonly MerchantManager $merchants, private readonly AccountTokens $tokens, private readonly AuditLogger $audit) {}

    /**
     * An application from the website. The answer to the visitor is the same whether
     * or not the email address is known, so nobody can find out who has an account.
     *
     * @param  array<string, mixed>  $business
     */
    public function register(array $business, string $email, string $locale): void
    {
        $known = User::query()->where('type', UserType::Merchant)->where('email', $email)->first();

        if ($known) {
            $this->remind($known);

            return;
        }

        try {
            DB::transaction(function () use ($business, $email, $locale) {
                $merchant = $this->merchants->add([...$business, 'email' => $email, 'source' => 'website']);
                Address::create([
                    ...collect($business)->only(Address::CONTACT)->all(), 'merchant_id' => $merchant->id, 'kind' => 'store', 'is_default' => true,
                    'name' => $merchant->contact_name, 'company' => $merchant->business_name, 'email' => $email, 'label' => $merchant->business_name,
                ]);
                $user = User::create(['type' => UserType::Merchant, 'merchant_id' => $merchant->id, 'name' => $merchant->contact_name, 'email' => $email, 'phone' => $merchant->phone, 'locale' => $locale]);
                $user->setRoles(Role::query()->where('key', self::ADMIN)->get());
                $this->audit->record('merchant.registered', "{$merchant->business_name} applied for a merchant account", $merchant, [], [], null, $user);
                $this->send($user, true);
            });
        } catch (UniqueConstraintViolationException) {
            // The same form was sent twice at once; the first one counts.
        }
    }

    /** @return Collection<int, Role> */
    public function roles(): Collection
    {
        return Role::query()->with('permissions')->where('audience', 'merchant')->orderByDesc('is_system')->orderBy('id')->get()->toBase();
    }

    /** @param  array{name: string, email: string, phone?: ?string}  $details */
    public function invite(User $actor, Merchant $merchant, array $details, string $roleUlid): User
    {
        return DB::transaction(function () use ($actor, $merchant, $details, $roleUlid) {
            $user = User::create([...$details, 'type' => UserType::Merchant, 'merchant_id' => $merchant->id, 'locale' => $actor->locale]);
            $user->setRoles([$this->role($roleUlid)]);
            $this->audit->record('merchant_user.invited', "Invited {$user->name} ({$user->email}) for {$merchant->business_name}", $user);
            $this->send($user, false);

            return $user;
        });
    }

    /** @param  array{name: string, phone?: ?string}  $details */
    public function update(User $actor, User $user, array $details, string $roleUlid): void
    {
        DB::transaction(function () use ($actor, $user, $details, $roleUlid) {
            $this->lock($user);
            $role = $this->role($roleUlid);

            if ($role->key !== self::ADMIN && $this->isAdmin($user)) {
                if ($actor->is($user)) {
                    throw new DomainRuleViolation(__('You cannot take the administrator role from yourself.'));
                }

                $this->assertNotLastAdmin($user);
            }

            $before = $user->roles->pluck('name')->all();
            $user->fill($details)->save();
            $user->setRoles([$role]);
            $this->audit->record('merchant_user.updated', "Updated {$user->name}", $user, ['roles' => $before], ['roles' => [$role->name]]);
        });
    }

    public function setActive(User $actor, User $user, bool $active): void
    {
        DB::transaction(function () use ($actor, $user, $active) {
            $this->lock($user);

            if (! $active) {
                if ($actor->is($user)) {
                    throw new DomainRuleViolation(__('You cannot deactivate your own account.'));
                }

                $this->assertNotLastAdmin($user);
                $this->tokens->revokeAll($user);
            }

            $user->update(['is_active' => $active]);
            $this->audit->record($active ? 'merchant_user.activated' : 'merchant_user.deactivated', ($active ? 'Reactivated ' : 'Deactivated ').$user->name, $user);
        });
    }

    public function resend(User $user): void
    {
        if ($user->hasPassword() || ! $user->is_active) {
            throw new DomainRuleViolation(__(':name has already joined.', ['name' => $user->name]));
        }

        DB::transaction(fn () => $this->send($user, false));
    }

    private function remind(User $user): void
    {
        if (! $user->is_active) {
            return;
        }

        $user->hasPassword()
            ? $user->notify(new PasswordResetLink($this->tokens->issue($user, AccountTokens::RESET)))
            : DB::transaction(fn () => $this->send($user, true));
    }

    private function send(User $user, bool $applied): void
    {
        $user->notify(new PortalInvitation($this->tokens->issue($user, AccountTokens::INVITE), $applied));
    }

    private function role(string $ulid): Role
    {
        return Role::query()->where('audience', 'merchant')->where('ulid', $ulid)->first() ?? throw new DomainRuleViolation(__('Choose a role from the list.'));
    }

    private function isAdmin(User $user): bool
    {
        return $user->roles()->where('key', self::ADMIN)->exists();
    }

    private function assertNotLastAdmin(User $user): void
    {
        $others = User::query()->where('type', UserType::Merchant)->where('merchant_id', $user->merchant_id)->where('is_active', true)->whereNotNull('password')
            ->whereKeyNot($user->id)->whereHas('roles', fn ($q) => $q->where('key', self::ADMIN))->exists();

        if ($this->isAdmin($user) && ! $others) {
            throw new DomainRuleViolation(__('A merchant account needs at least one active administrator.'));
        }
    }

    private function lock(User $user): void
    {
        Merchant::query()->whereKey($user->merchant_id)->lockForUpdate()->first();
        $user->refresh()->unsetRelation('roles');
    }
}
