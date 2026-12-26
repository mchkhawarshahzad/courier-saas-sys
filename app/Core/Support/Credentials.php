<?php

namespace App\Core\Support;

/** Fields for accounts at other companies. A secret is never shown again, so leaving it empty keeps it. */
class Credentials
{
    /**
     * @param  array<string, array{0: string, 1: bool, 2: bool, 3?: string, 4?: array<string, string>}>  $fields  key => label, secret, needed, hint, choices
     * @return array<string, list<string>>
     */
    public static function rules(array $fields, bool $exists): array
    {
        return array_map(fn ($f) => [$f[2] && ! ($f[1] && $exists) ? 'required' : 'nullable', 'string', 'max:300', ...(isset($f[4]) ? ['in:'.implode(',', array_keys($f[4]))] : [])], $fields);
    }
}
