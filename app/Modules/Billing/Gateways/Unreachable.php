<?php

namespace App\Modules\Billing\Gateways;

use RuntimeException;

/** No answer, or none that can be read. What we asked for may have happened. */
class Unreachable extends RuntimeException {}
