<?php

namespace App\Modules\Messaging;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

class Phone
{
    /** "0300 1234567" in Pakistan is +923001234567. Null when it cannot be a number. */
    public static function international(?string $number, string $country): ?string
    {
        if (! filled($number)) {
            return null;
        }

        $util = PhoneNumberUtil::getInstance();

        try {
            $parsed = $util->parse($number, $country);
        } catch (NumberParseException) {
            return null;
        }

        return $util->isPossibleNumber($parsed) ? $util->format($parsed, PhoneNumberFormat::E164) : null;
    }
}
