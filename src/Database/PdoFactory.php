<?php
declare(strict_types=1);

namespace Library\Database;

use Library\Configuration\Options\DatabaseOptions;
use PDO;

final class PdoFactory
{
    public static function create(DatabaseOptions $options): PDO
    {
        $connection = new PDO($options->dsn(), $options->username, $options->password(), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $connection->exec("SET SESSION time_zone = '+00:00'");

        return $connection;
    }
}
