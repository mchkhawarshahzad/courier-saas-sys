<?php

namespace App\Modules\Billing\Gateways;

use RuntimeException;

/** The gateway said no, in words for the owner of the card. */
class Declined extends RuntimeException {}
