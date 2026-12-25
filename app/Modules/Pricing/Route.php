<?php

namespace App\Modules\Pricing;

/** Where a parcel goes, as far as prices care. */
final readonly class Route
{
    /**
     * @param  array{country: string, city?: ?string, postal_code?: ?string}  $from
     * @param  array{country: string, city?: ?string, postal_code?: ?string}  $to
     * @param  string|null  $km  null when a position is missing
     */
    public function __construct(public array $from, public array $to, public ?string $km = null) {}

    public function scope(): string
    {
        return $this->from['country'] === $this->to['country'] ? 'domestic' : 'international';
    }
}
