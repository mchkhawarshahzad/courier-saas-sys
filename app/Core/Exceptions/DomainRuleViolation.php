<?php

namespace App\Core\Exceptions;

use RuntimeException;

/**
 * A business rule refused the action. The message is written for the person
 * using the screen; web requests return to the form with it.
 */
class DomainRuleViolation extends RuntimeException {}
