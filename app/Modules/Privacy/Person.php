<?php

namespace App\Modules\Privacy;

use App\Modules\Identity\Models\User;

/**
 * Who a request is about. A signed-in customer is known by the account alone: a
 * telephone number typed into a profile proves nothing. Staff who checked who is
 * asking also use the number and the address.
 */
final class Person
{
    /**
     * @param  list<User>  $accounts
     * @param  list<string>  $phones  digits, in every way the number may have been written
     */
    public function __construct(public readonly array $accounts = [], public readonly array $phones = [], public readonly ?string $email = null) {}

    public static function digits(string $phone): string
    {
        return (string) preg_replace('/\D/', '', $phone);
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_map(fn (User $u) => $u->id, $this->accounts);
    }
}
