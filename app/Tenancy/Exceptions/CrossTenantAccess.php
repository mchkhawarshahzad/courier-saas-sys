<?php

namespace App\Tenancy\Exceptions;

use LogicException;

class CrossTenantAccess extends LogicException
{
    public static function writing(string $model): self
    {
        return new self("Refused to write a {$model} that belongs to another tenant.");
    }
}
