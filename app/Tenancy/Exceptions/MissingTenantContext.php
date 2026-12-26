<?php

namespace App\Tenancy\Exceptions;

use LogicException;

class MissingTenantContext extends LogicException
{
    public function __construct()
    {
        parent::__construct('Tenant data was accessed without a tenant context.');
    }
}
