<?php

namespace App\Modules\Merchants\Enums;

enum MerchantStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Suspended = 'suspended';
    case Rejected = 'rejected';

    public function label(): string
    {
        return ucfirst($this->value === 'pending' ? 'waiting for approval' : $this->value);
    }

    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'warn',
            self::Active => 'good',
            self::Suspended => 'bad',
            self::Rejected => 'mute',
        };
    }

    /** @return list<self> */
    public function next(): array
    {
        return match ($this) {
            self::Pending => [self::Active, self::Rejected],
            self::Active => [self::Suspended],
            self::Suspended, self::Rejected => [self::Active],
        };
    }
}
