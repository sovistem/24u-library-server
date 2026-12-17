<?php
declare(strict_types=1);

namespace Library\Auth;

use RuntimeException;

final class LoginLimitException extends RuntimeException
{
    /** No retry estimate means that a reservation could not be made safely. */
    public function __construct(public readonly ?int $retryAfter = null)
    {
        parent::__construct('Login reservation rejected.');
    }
}
