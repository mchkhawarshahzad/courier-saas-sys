<?php

namespace App\Core\Money;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;
use Stringable;

/**
 * An exact amount in one currency. Four decimals, matching DECIMAL(19,4).
 * Floats are refused because they cannot represent most decimal amounts.
 */
final class Money implements Stringable
{
    public const SCALE = 4;

    private function __construct(
        private readonly BigDecimal $amount,
        public readonly string $currency,
    ) {}

    public static function of(string|int|float|BigDecimal $amount, string $currency): self
    {
        if (is_float($amount)) {
            throw new InvalidArgumentException('Money cannot be created from a float. Pass a string.');
        }

        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException("Invalid currency code [{$currency}].");
        }

        return new self(BigDecimal::of($amount)->toScale(self::SCALE, RoundingMode::HalfUp), $currency);
    }

    public static function zero(string $currency): self
    {
        return self::of(0, $currency);
    }

    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amount->plus($other->amount), $this->currency);
    }

    public function minus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amount->minus($other->amount), $this->currency);
    }

    public function times(string|int $factor): self
    {
        return self::of($this->amount->multipliedBy($factor), $this->currency);
    }

    public function dividedBy(string|int $divisor): self
    {
        return new self($this->amount->dividedBy($divisor, self::SCALE, RoundingMode::HalfUp), $this->currency);
    }

    /** To the decimals the currency really has. */
    public function rounded(): self
    {
        return self::of($this->amount->toScale(self::minorDigits($this->currency), RoundingMode::HalfUp), $this->currency);
    }

    /** This amount × part ÷ whole, rounded to the currency. */
    public function share(string|int $part, string|int $whole): self
    {
        return self::of($this->amount->multipliedBy($part)->dividedBy($whole, 12, RoundingMode::HalfUp)->toScale(self::minorDigits($this->currency), RoundingMode::HalfUp), $this->currency);
    }

    public function negated(): self
    {
        return new self($this->amount->negated(), $this->currency);
    }

    public function isPositive(): bool
    {
        return $this->amount->isPositive();
    }

    public function isMoreThan(self $other): bool
    {
        $this->assertSameCurrency($other);

        return $this->amount->isGreaterThan($other->amount);
    }

    public static function least(self $a, self $b): self
    {
        return $a->isMoreThan($b) ? $b : $a;
    }

    public function isZero(): bool
    {
        return $this->amount->isZero();
    }

    public function isNegative(): bool
    {
        return $this->amount->isNegative();
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->amount->isEqualTo($other->amount);
    }

    /** The exact value, as stored. */
    public function amount(): string
    {
        return (string) $this->amount;
    }

    /** For people: currency code, grouping, and the currency's number of decimals. */
    public function format(): string
    {
        $digits = self::minorDigits($this->currency);
        $rounded = (string) $this->amount->toScale($digits, RoundingMode::HalfUp);
        [$whole, $fraction] = array_pad(explode('.', $rounded, 2), 2, null);
        $sign = str_starts_with($whole, '-') ? '-' : '';
        $grouped = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', ltrim($whole, '-'));

        return "{$this->currency} {$sign}{$grouped}".($fraction !== null ? ".{$fraction}" : '');
    }

    /** Decimals of the currency under ISO 4217. Charges are rounded to them, so they must not vary with the server's ICU version. */
    public static function minorDigits(string $currency): int
    {
        return match ($currency) {
            'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' => 0,
            'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' => 3,
            'CLF', 'UYW' => 4,
            default => 2,
        };
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException("Cannot combine {$this->currency} with {$other->currency}.");
        }
    }

    public function __toString(): string
    {
        return $this->format();
    }
}
