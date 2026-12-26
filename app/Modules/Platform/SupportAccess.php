<?php

namespace App\Modules\Platform;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Modules\Platform\Models\SupportAccessGrant;
use App\Modules\Platform\Notifications\SupportAccessRequested;
use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Time-limited entry to a company's panel, given and withdrawn by that company. */
class SupportAccess
{
    /** Unanswered requests lapse after this many days. */
    private const REQUEST_DAYS = 7;

    public function __construct(private readonly AuditLogger $audit) {}

    public function request(PlatformAdmin $admin, Tenant $tenant, string $level, int $minutes, string $reason): SupportAccessGrant
    {
        if ($tenant->status !== TenantStatus::Active) {
            throw new DomainRuleViolation('Support access is available for active companies only.');
        }

        return DB::transaction(function () use ($admin, $tenant, $level, $minutes, $reason) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();
            $open = SupportAccessGrant::query()->where('tenant_id', $tenant->id)->where('platform_admin_id', $admin->id)
                ->where(fn ($q) => $q->where('status', 'requested')->orWhere(fn ($q) => $q->where('status', 'approved')->where('expires_at', '>', now())))
                ->exists();

            if ($open) {
                throw new DomainRuleViolation('You already have an open request or session for this company.');
            }

            $grant = SupportAccessGrant::create([
                'tenant_id' => $tenant->id,
                'platform_admin_id' => $admin->id,
                'access_level' => $level,
                'requested_minutes' => $minutes,
                'reason' => $reason,
                'status' => 'requested',
            ]);
            $this->audit->record('support_access.requested', "Asked for {$this->describe($grant)}", $grant, [], ['reason' => $reason], $tenant);

            User::query()->where('tenant_id', $tenant->id)->staff()->where('is_active', true)->whereNotNull('password')
                ->whereHas('roles', fn ($q) => $q->where('key', 'owner')->orWhereHas('permissions', fn ($q) => $q->where('key', 'support_access.manage')))
                ->get()->each(fn (User $user) => $user->notify(new SupportAccessRequested($grant)));

            return $grant;
        });
    }

    public function approve(User $decider, SupportAccessGrant $grant): void
    {
        $this->decide($grant, 'requested', function (SupportAccessGrant $grant) use ($decider) {
            $grant->fill(['status' => 'approved', 'decided_by' => $decider->id, 'decided_at' => now(), 'expires_at' => now()->addMinutes($grant->requested_minutes)]);
        }, 'support_access.approved', 'Approved');
    }

    public function deny(User $decider, SupportAccessGrant $grant): void
    {
        $this->decide($grant, 'requested', function (SupportAccessGrant $grant) use ($decider) {
            $grant->fill(['status' => 'denied', 'decided_by' => $decider->id, 'decided_at' => now()]);
        }, 'support_access.denied', 'Denied');
    }

    /** Ends a running session. The next request made with it is refused. */
    public function revoke(SupportAccessGrant $grant): void
    {
        $this->decide($grant, 'approved', fn (SupportAccessGrant $grant) => $grant->fill(['status' => 'revoked', 'entry_token_hash' => null]), 'support_access.revoked', 'Revoked');
    }

    /** A link that opens the company's panel. Works once, within one minute. */
    public function entryUrl(PlatformAdmin $admin, SupportAccessGrant $grant): string
    {
        if ($grant->platform_admin_id !== $admin->id || ! $grant->isUsable()) {
            throw new DomainRuleViolation('This access is no longer valid.');
        }

        $token = Str::random(64);
        $grant->update(['entry_token_hash' => hash('sha256', $token), 'entry_token_expires_at' => now()->addMinute()]);

        return $grant->tenant->url("/support/enter/{$token}");
    }

    /** Runs on the company's host. Returns the stand-in account to sign in as. */
    public function enter(string $token): ?User
    {
        return DB::transaction(function () use ($token) {
            $grant = SupportAccessGrant::query()->where('entry_token_hash', hash('sha256', $token))
                ->where('entry_token_expires_at', '>', now())->lockForUpdate()->first();

            if (! $grant?->isUsable()) {
                return null;
            }

            $grant->update(['entry_token_hash' => null, 'last_used_at' => now()]);

            $user = User::query()->firstOrNew(['type' => UserType::Support, 'platform_admin_id' => $grant->platform_admin_id]);
            $user->fill(['name' => $grant->admin->name.' (platform support)', 'email' => $grant->admin->email])->save();
            $user->supportGrant = $grant;

            return $user;
        });
    }

    public function expireStale(): int
    {
        return SupportAccessGrant::query()
            ->where(fn ($q) => $q->where('status', 'approved')->where('expires_at', '<=', now()))
            ->orWhere(fn ($q) => $q->where('status', 'requested')->where('created_at', '<=', now()->subDays(self::REQUEST_DAYS)))
            ->update(['status' => 'expired', 'entry_token_hash' => null]);
    }

    private function decide(SupportAccessGrant $grant, string $from, callable $change, string $action, string $verb): void
    {
        DB::transaction(function () use ($grant, $from, $change, $action, $verb) {
            /** @var SupportAccessGrant $locked */
            $locked = SupportAccessGrant::query()->whereKey($grant->id)->lockForUpdate()->firstOrFail();

            if ($locked->currentStatus() !== $from) {
                throw new DomainRuleViolation(__('This request is already :status.', ['status' => $locked->currentStatus()]));
            }

            $change($locked);
            $locked->save();
            $this->audit->record($action, "{$verb} {$this->describe($locked)} for {$locked->admin->name}", $locked, [], [], $locked->tenant);
        });
    }

    private function describe(SupportAccessGrant $grant): string
    {
        return strtolower($grant->levelLabel()).' support access for '.$grant->requested_minutes.' minutes';
    }
}
