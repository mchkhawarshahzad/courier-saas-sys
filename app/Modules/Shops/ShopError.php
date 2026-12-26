<?php

namespace App\Modules\Shops;

use RuntimeException;

/** A shop could not be asked or told something. */
class ShopError extends RuntimeException
{
    /** @param  bool  $again  whether the same call may work later */
    public function __construct(string $message, public readonly bool $again = false, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
