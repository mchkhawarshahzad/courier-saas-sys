<?php

namespace App\Core\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Whole days in the company's time zone, as the UTC range to query. */
final readonly class Period
{
    private function __construct(public CarbonImmutable $from, public CarbonImmutable $to) {}

    public static function between(string $from, string $to): self
    {
        $zone = LocalTime::timezone();

        return new self(CarbonImmutable::parse($from, $zone)->startOfDay(), CarbonImmutable::parse($to, $zone)->startOfDay());
    }

    public static function lastDays(int $days): self
    {
        $today = CarbonImmutable::now(LocalTime::timezone())->startOfDay();

        return new self($today->subDays($days - 1), $today);
    }

    /** @return array{CarbonInterface, CarbonInterface} first moment, and first moment after */
    public function range(): array
    {
        return [$this->from->utc(), $this->to->addDay()->utc()];
    }

    public function days(): int
    {
        return (int) round($this->from->diffInDays($this->to, true)) + 1;
    }
}
