<?php
declare(strict_types=1);

namespace Library\Tests\Support;

use Library\Configuration\Options\DatabaseOptions;
use PHPUnit\Framework\Assert;

/** Keep integration tests on the disposable local database, independent of application settings. */
final class IntegrationDatabase
{
    public static function options(): DatabaseOptions
    {
        $port = getenv('LIBRARY_TEST_DB_PORT');
        $password = getenv('LIBRARY_TEST_DB_PASSWORD');
        if (!$port || !$password) {
            Assert::markTestSkipped('Run sh tests/Docker/migrations.sh to provision an isolated database.');
        }

        return new DatabaseOptions('mysql', '127.0.0.1', (int) $port, 'library_test', 'test_user', $password, 'utf8mb4');
    }
}
