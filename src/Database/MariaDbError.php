<?php
declare(strict_types=1);

namespace Library\Database;

use PDOException;

/** Named MariaDB driver error numbers (PDOException::$errorInfo[1]). */
final class MariaDbError
{
    public const int DUPLICATE_KEY = 1062;
    public const int DEADLOCK = 1213;

    public static function is(PDOException $error, int $number): bool
    {
        return ($error->errorInfo[1] ?? null) === $number;
    }
}
