<?php

namespace App\Modules\Identity\Enums;

enum UserType: string
{
    case Staff = 'staff';

    /** Stands in for one platform admin during approved support access. Never signs in with a password. */
    case Support = 'support';
}
