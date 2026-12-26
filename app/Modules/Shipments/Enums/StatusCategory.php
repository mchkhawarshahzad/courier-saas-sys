<?php

namespace App\Modules\Shipments\Enums;

/** What a status means to the system. Companies name and add statuses; every one belongs to a category. */
enum StatusCategory: string
{
    case Booked = 'booked';
    case Pickup = 'pickup';
    case Facility = 'facility';
    case Transit = 'transit';
    case OutForDelivery = 'out_for_delivery';
    case Failed = 'failed';
    case Held = 'held';
    case Damaged = 'damaged';
    case Returning = 'returning';
    case Delivered = 'delivered';
    case Returned = 'returned';
    case Cancelled = 'cancelled';
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::Booked => 'Booked',
            self::Pickup => 'In pickup',
            self::Facility => 'At a branch',
            self::Transit => 'In transit',
            self::OutForDelivery => 'Out for delivery',
            self::Failed => 'Failed',
            self::Held => 'On hold',
            self::Damaged => 'Damaged',
            self::Returning => 'Returning',
            self::Delivered => 'Delivered',
            self::Returned => 'Returned',
            self::Cancelled => 'Cancelled',
            self::Lost => 'Lost',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Delivered => 'good',
            self::Facility, self::Transit, self::OutForDelivery => 'info',
            self::Failed, self::Held, self::Returning => 'warn',
            self::Damaged, self::Lost => 'bad',
            default => 'mute',
        };
    }

    public function isClosed(): bool
    {
        return in_array($this, [self::Delivered, self::Returned, self::Cancelled, self::Lost], true);
    }

    /** The parcel is given to a person for good, so it needs a proof. */
    public function isHandOver(): bool
    {
        return $this === self::Delivered || $this === self::Returned;
    }

    /** The parcel is now physically at the branch that records the status. */
    public function arrives(): bool
    {
        return $this === self::Facility;
    }

    /** The parcel is no longer at any branch. */
    public function departs(): bool
    {
        return $this === self::Transit || $this->isClosed();
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_combine(array_column(self::cases(), 'value'), array_map(fn (self $c) => __($c->label()), self::cases()));
    }

    /**
     * The groups on the dashboard. Every category is in exactly one, so the groups add up to the total.
     *
     * @return array<string, array{label: string, categories: list<self>}>
     */
    public static function groups(): array
    {
        return [
            'pending' => ['label' => 'Pending', 'categories' => [self::Booked, self::Pickup]],
            'in_transit' => ['label' => 'In transit', 'categories' => [self::Facility, self::Transit]],
            'out_for_delivery' => ['label' => 'Out for delivery', 'categories' => [self::OutForDelivery]],
            'delivered' => ['label' => 'Delivered', 'categories' => [self::Delivered]],
            'failed' => ['label' => 'Failed', 'categories' => [self::Failed]],
            'returned' => ['label' => 'Returned', 'categories' => [self::Returning, self::Returned]],
            'held' => ['label' => 'On hold', 'categories' => [self::Held]],
            'problem' => ['label' => 'Lost or damaged', 'categories' => [self::Lost, self::Damaged]],
            'cancelled' => ['label' => 'Cancelled', 'categories' => [self::Cancelled]],
        ];
    }
}
