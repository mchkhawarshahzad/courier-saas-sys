<?php

namespace App\Core\Support;

class Csv
{
    /** Spreadsheets run a cell that starts with one of these as a formula, so it is quoted as text. */
    public static function safe(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) && ! is_numeric($value) ? "'".$value : $value;
    }
}
