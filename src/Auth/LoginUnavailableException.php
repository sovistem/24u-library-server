<?php
declare(strict_types=1);

namespace Library\Auth;

use RuntimeException;
use Throwable;

/** Login cannot be processed safely right now (for example the database failed); maps to HTTP 503. */
final class LoginUnavailableException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('Login unavailable.', previous: $previous);
    }
}
