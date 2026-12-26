<?php

namespace App\Modules\Branches\Enums;

enum BranchType: string
{
    case HeadOffice = 'head_office';
    case RegionalOffice = 'regional_office';
    case Hub = 'hub';
    case SortingCentre = 'sorting_centre';
    case Branch = 'branch';
    case FranchiseOffice = 'franchise_office';
    case PickupCentre = 'pickup_centre';
    case DeliveryCentre = 'delivery_centre';

    public function label(): string
    {
        return match ($this) {
            self::HeadOffice => 'Head office',
            self::RegionalOffice => 'Regional office',
            self::Hub => 'Hub',
            self::SortingCentre => 'Sorting centre',
            self::Branch => 'Branch',
            self::FranchiseOffice => 'Franchise office',
            self::PickupCentre => 'Pickup centre',
            self::DeliveryCentre => 'Delivery centre',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_combine(array_column(self::cases(), 'value'), array_map(fn (self $t) => __($t->label()), self::cases()));
    }
}
