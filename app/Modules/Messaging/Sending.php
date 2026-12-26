<?php

namespace App\Modules\Messaging;

use RuntimeException;

/** A message that did not go out: either trying again may help, or it will not. */
class Sending extends RuntimeException
{
    private function __construct(string $message, public readonly bool $again)
    {
        parent::__construct(mb_substr($message, 0, 480));
    }

    public static function later(string $why): self
    {
        return new self($why, true);
    }

    public static function never(string $why): self
    {
        return new self($why, false);
    }
}
