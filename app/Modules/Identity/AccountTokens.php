<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\AccountToken;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Single-use links for invitations and password resets. Only a hash is stored,
 * and every lookup includes the current tenant, so a link works on one host only.
 */
class AccountTokens
{
    public const INVITE = 'invite';

    public const RESET = 'password_reset';

    public function __construct(private readonly TenantContext $context) {}

    /** Issues a link token and cancels the account's earlier ones. */
    public function issue(User|PlatformAdmin $account, string $purpose): string
    {
        $plain = Str::random(64);

        DB::transaction(function () use ($account, $purpose, $plain) {
            $this->revokeAll($account);
            AccountToken::create([
                'tenant_id' => $account instanceof User ? $account->tenant_id : null,
                'account_type' => $this->type($account),
                'account_id' => $account->id,
                'purpose' => $purpose,
                'token_hash' => hash('sha256', $plain),
                'expires_at' => $purpose === self::INVITE
                    ? now()->addHours(config('platform.invite_expires_hours'))
                    : now()->addMinutes(config('platform.reset_expires_minutes')),
            ]);
        });

        return $plain;
    }

    public function account(string $plain, UserType $type = UserType::Staff): User|PlatformAdmin|null
    {
        $token = $this->usable($plain)->first();

        return $token ? $this->resolve($token, $type) : null;
    }

    /** Sets the password and burns the token. Returns null if the link is no longer valid. */
    public function redeem(string $plain, string $password, UserType $type = UserType::Staff): User|PlatformAdmin|null
    {
        return DB::transaction(function () use ($plain, $password, $type) {
            $token = $this->usable($plain)->lockForUpdate()->first();
            $account = $token ? $this->resolve($token, $type) : null;

            if ($account === null) {
                return null;
            }

            $account->forceFill(['password' => $password, 'remember_token' => Str::random(60)]);

            if ($account instanceof User) {
                $account->email_verified_at ??= now();
            }

            $account->save();
            $this->revokeAll($account);

            return $account;
        });
    }

    public function revokeAll(User|PlatformAdmin $account): void
    {
        AccountToken::query()
            ->where('account_type', $this->type($account))
            ->where('account_id', $account->id)
            ->whereNull('used_at')
            ->update(['used_at' => now()]);
    }

    /** @return Builder<AccountToken> */
    private function usable(string $plain): Builder
    {
        return AccountToken::query()
            ->where('token_hash', hash('sha256', $plain))
            ->where('account_type', $this->context->isPlatform() ? 'platform_admin' : 'user')
            ->when(
                $this->context->isPlatform(),
                fn ($q) => $q->whereNull('tenant_id'),
                fn ($q) => $q->where('tenant_id', $this->context->idOrFail()),
            )
            ->whereNull('used_at')
            ->where('expires_at', '>', now());
    }

    private function resolve(AccountToken $token, UserType $type): User|PlatformAdmin|null
    {
        $query = $token->account_type === 'user' ? User::query()->where('type', $type) : PlatformAdmin::query();

        /** @var User|PlatformAdmin|null */
        return $query->where('is_active', true)->find($token->account_id);
    }

    private function type(User|PlatformAdmin $account): string
    {
        return $account instanceof User ? 'user' : 'platform_admin';
    }
}
