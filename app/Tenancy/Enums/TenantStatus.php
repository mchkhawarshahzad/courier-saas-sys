<?php

namespace App\Tenancy\Enums;

enum TenantStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Suspended = 'suspended';
    case Rejected = 'rejected';
    case Terminated = 'terminated';

    /** @return list<self> */
    public function next(): array
    {
        return match ($this) {
            self::Pending => [self::Active, self::Rejected],
            self::Active => [self::Suspended, self::Terminated],
            self::Suspended => [self::Active, self::Terminated],
            self::Rejected, self::Terminated => [],
        };
    }

    public function canBecome(self $to): bool
    {
        return in_array($to, $this->next(), true);
    }

    public function label(): string
    {
        return $this === self::Pending ? 'Awaiting approval' : ucfirst($this->value);
    }

    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'info',
            self::Active => 'good',
            self::Suspended => 'warn',
            self::Rejected, self::Terminated => 'bad',
        };
    }
}
