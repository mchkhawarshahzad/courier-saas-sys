<?php

namespace App\Modules\Riders;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Billing\Entitlements;
use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\Models\Zone;
use App\Modules\Dispatch\OperationsChanged;
use App\Modules\Identity\AccountTokens;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\Models\RiderShift;
use App\Modules\Riders\Models\Vehicle;
use App\Modules\Riders\Notifications\RiderInvitation;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Riders, their accounts, and their working hours. */
class RiderManager
{
    /** What a rider does => the default role behind it. */
    public const WORK = ['pickups' => 'pickup_rider', 'deliveries' => 'delivery_rider'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly Entitlements $entitlements,
        private readonly AccountTokens $tokens,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{name: string, email: string, phone?: ?string, locale?: ?string}  $person
     * @param  array<string, mixed>  $details  columns of riders, with branch and vehicle as ulids
     * @param  list<string>  $work
     * @param  list<string>  $zones  ulids
     */
    public function create(User $actor, array $person, array $details, array $work, array $zones = []): Rider
    {
        return DB::transaction(function () use ($actor, $person, $details, $work, $zones) {
            $this->entitlements->reserveRider($this->context->tenantOrFail());
            $user = User::create([...$person, 'type' => UserType::Rider]);
            $user->setRoles($this->roles($work));
            $rider = Rider::create(['user_id' => $user->id, ...$this->resolve($actor, $details)]);
            $this->serve($rider, $zones);
            $this->audit->record('rider.created', "Added the rider {$user->name}", $rider);
            $this->invite($user);

            return $rider;
        });
    }

    /**
     * @param  array<string, mixed>  $person
     * @param  array<string, mixed>  $details
     * @param  list<string>  $work
     * @param  list<string>  $zones
     */
    public function update(User $actor, Rider $rider, array $person, array $details, array $work, array $zones): void
    {
        DB::transaction(function () use ($actor, $rider, $person, $details, $work, $zones) {
            $data = $this->resolve($actor, $details);

            if ($data['branch_id'] !== $rider->branch_id && $rider->runs()->where('status', '!=', 'finished')->exists()) {
                throw new DomainRuleViolation(__('This rider has an open run. Finish it before changing the branch.'));
            }

            $user = $rider->user;
            $user->fill($person)->save();

            if ($user->wasChanged('email')) {
                $this->tokens->revokeAll($user);
            }

            $user->setRoles($this->roles($work));
            $rider->update($data);
            $this->serve($rider, $zones);
            $this->audit->recordChanges('rider.updated', "Updated the rider {$user->name}", $rider);
        });
    }

    public function setActive(Rider $rider, bool $active): void
    {
        DB::transaction(function () use ($rider, $active) {
            $user = User::query()->lockForUpdate()->findOrFail($rider->user_id);

            if ($user->is_active === $active) {
                return;
            }

            if ($active) {
                $this->entitlements->reserveRider($this->context->tenantOrFail());
            } elseif ($rider->runs()->where('status', '!=', 'finished')->exists()) {
                throw new DomainRuleViolation(__('This rider has an open run. Finish it first.'));
            } else {
                $this->tokens->revokeAll($user);
            }

            $user->update(['is_active' => $active]);
            $this->audit->record($active ? 'rider.activated' : 'rider.deactivated', ($active ? 'Reactivated' : 'Deactivated')." the rider {$user->name}", $rider);
        });
    }

    public function resend(Rider $rider): void
    {
        if ($rider->user->hasPassword() || ! $rider->user->is_active) {
            throw new DomainRuleViolation(__(':name has already joined.', ['name' => $rider->user->name]));
        }

        $this->invite($rider->user);
    }

    /** A shift may not overlap another of the same rider. */
    public function plan(Rider $rider, Carbon $from, Carbon $until): RiderShift
    {
        return DB::transaction(function () use ($rider, $from, $until) {
            Rider::query()->lockForUpdate()->findOrFail($rider->id);

            if ($until->lessThanOrEqualTo($from) || $from->diffInHours($until) > 16) {
                throw new DomainRuleViolation(__('A shift ends after it starts and lasts at most 16 hours.'));
            }

            if ($rider->shifts()->where('starts_at', '<', $until)->where('ends_at', '>', $from)->exists()) {
                throw new DomainRuleViolation(__(':name already has a shift at that time.', ['name' => $rider->user->name]));
            }

            return RiderShift::create(['rider_id' => $rider->id, 'starts_at' => $from, 'ends_at' => $until]);
        });
    }

    public function cancel(RiderShift $shift): void
    {
        if ($shift->checked_in_at !== null) {
            throw new DomainRuleViolation(__('This shift has started, so it stays in the attendance record.'));
        }

        $shift->delete();
    }

    /** Starts the planned shift, or an unplanned one of eight hours. */
    public function checkIn(Rider $rider): RiderShift
    {
        return DB::transaction(function () use ($rider) {
            Rider::query()->lockForUpdate()->findOrFail($rider->id);

            if ($open = $rider->duty()->first()) {
                return $open;
            }

            $shift = $rider->shifts()->whereNull('checked_in_at')->where('starts_at', '<', now()->addHours(3))->where('ends_at', '>', now())->first()
                ?? RiderShift::create(['rider_id' => $rider->id, 'starts_at' => now(), 'ends_at' => now()->addHours(8)]);
            $shift->update(['checked_in_at' => now()]);
            $rider->update(['on_break' => false]);
            $rider->unsetRelation('duty');
            OperationsChanged::announce('riders');

            return $shift;
        });
    }

    public function checkOut(Rider $rider): void
    {
        DB::transaction(function () use ($rider) {
            if ($rider->runs()->where('status', 'started')->exists()) {
                throw new DomainRuleViolation(__('Finish your run before you end the shift.'));
            }

            $rider->duty()->first()?->update(['checked_out_at' => now()]);
            $rider->update(['on_break' => false]);
            $rider->unsetRelation('duty');
            OperationsChanged::announce('riders');
        });
    }

    public function setBreak(Rider $rider, bool $on): void
    {
        if ($rider->duty()->doesntExist()) {
            throw new DomainRuleViolation(__('Start your shift first.'));
        }

        $rider->update(['on_break' => $on]);
        OperationsChanged::announce('riders');
    }

    /** @param  array{0: string, 1: string}|null  $position */
    public static function seen(Rider $rider, ?array $position): void
    {
        if ($position !== null) {
            $rider->update(['last_latitude' => $position[0], 'last_longitude' => $position[1], 'last_seen_at' => now()]);
        }
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function resolve(User $actor, array $details): array
    {
        $branch = Branch::query()->visibleTo($actor)->where('is_active', true)->where('ulid', $details['branch'])->first() ?? throw new DomainRuleViolation(__('Choose a branch you work with.'));
        $vehicle = ($details['vehicle'] ?? null) ? (Vehicle::query()->visibleTo($actor)->where('is_active', true)->where('ulid', $details['vehicle'])->first() ?? throw new DomainRuleViolation(__('Choose a vehicle that is in use.'))) : null;
        unset($details['branch'], $details['vehicle']);

        return [...$details, 'branch_id' => $branch->id, 'vehicle_id' => $vehicle?->id];
    }

    /** @param  list<string>  $zones */
    private function serve(Rider $rider, array $zones): void
    {
        $found = Zone::query()->where('branch_id', $rider->branch_id)->whereIn('ulid', $zones)->pluck('id');
        $rider->zones()->sync($found->mapWithKeys(fn ($id) => [$id => ['tenant_id' => $rider->tenant_id]])->all());
    }

    /**
     * @param  list<string>  $work
     * @return iterable<Role>
     */
    private function roles(array $work): iterable
    {
        if ($work === []) {
            throw new DomainRuleViolation(__('Choose whether the rider collects, delivers or both.'));
        }

        return Role::query()->where('audience', 'rider')->whereIn('key', array_values(array_intersect_key(self::WORK, array_flip($work))))->get();
    }

    private function invite(User $user): void
    {
        $user->notify(new RiderInvitation($this->tokens->issue($user, AccountTokens::INVITE)));
    }
}
