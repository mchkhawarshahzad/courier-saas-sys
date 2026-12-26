<?php

namespace Tests\Unit;

use App\Core\Support\BrandColor;
use PHPUnit\Framework\TestCase;

class BrandColorTest extends TestCase
{
    /** Whatever a company picks, text on it and text made from it must meet WCAG AA. */
    public function test_any_colour_stays_readable(): void
    {
        mt_srand(7);

        for ($i = 0; $i < 500; $i++) {
            $hex = sprintf('#%06x', mt_rand(0, 0xFFFFFF));
            $this->assertGreaterThanOrEqual(4.5, BrandColor::contrast(BrandColor::ink($hex), $hex), "ink on {$hex}");
            $this->assertGreaterThanOrEqual(4.5, BrandColor::contrast(BrandColor::readableOn($hex, '#ffffff'), '#ffffff'), "{$hex} on white");
            $this->assertGreaterThanOrEqual(4.5, BrandColor::contrast(BrandColor::readableOn($hex, '#151f25'), '#151f25'), "{$hex} on dark");
        }
    }

    public function test_only_plain_hex_is_valid(): void
    {
        $this->assertTrue(BrandColor::isValid('#0f4c5c'));

        foreach ([null, '', 'red', '#fff', '#0f4c5c;}', "#0f4c5c\n"] as $bad) {
            $this->assertFalse(BrandColor::isValid($bad), var_export($bad, true));
        }
    }
}
