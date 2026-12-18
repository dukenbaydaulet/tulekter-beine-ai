<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A PixVerse API failure, carrying the PixVerse CLI exit code it corresponds to (3 token, 4 credits, 5 generation,
 * 6 input, 7 no free slot) and PixVerse's own error code.
 */
class PixverseException extends RuntimeException
{
    public function __construct(string $message, public readonly int $exitCode = 1, public readonly int $pixverseCode = 0)
    {
        parent::__construct($message);
    }
}
