<?php

namespace App\Modules\Identity\Enums;

enum UserType: string
{
    case Staff = 'staff';

    /** Stands in for one platform admin during approved support access. Never signs in with a password. */
    case Support = 'support';

    /** Works for one merchant, in the merchant portal. */
    case Merchant = 'merchant';

    /** Collects and delivers. Works in the rider area and sees only assigned work. */
    case Rider = 'rider';

    /** Has an account on the public website. */
    case Customer = 'customer';
}
