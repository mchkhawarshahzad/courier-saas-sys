<?php

namespace App\Modules\Billing\Enums;

enum SubscriptionStatus: string
{
    case Trialing = 'trialing';
    case Active = 'active';
    case Grace = 'grace';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    /** Whether staff can use the panel. */
    public function givesAccess(): bool
    {
        return in_array($this, [self::Trialing, self::Active, self::Grace], true);
    }

    /** @return list<self> statuses that count as recurring revenue */
    public static function paying(): array
    {
        return [self::Active, self::Grace];
    }

    public function label(): string
    {
        return match ($this) {
            self::Trialing => 'Trial',
            self::Grace => 'In grace period',
            default => ucfirst($this->value),
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Trialing => 'info',
            self::Active => 'good',
            self::Grace => 'warn',
            self::Expired, self::Cancelled => 'bad',
        };
    }
}
