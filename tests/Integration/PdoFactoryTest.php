<?php
declare(strict_types=1);

namespace Library\Tests\Integration;

use Library\Bootstrap\ContainerFactory;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\TestConfiguration;
use PDO;
use PHPUnit\Framework\TestCase;

/** Exercise the real PDO driver against an isolated MariaDB instance using synthetic credentials. */
final class PdoFactoryTest extends TestCase
{
    /** Verify that consumers share one connection with native prepares, UTC and associative fetches. */
    public function testContainerSharesConfiguredMariaDbConnection(): void
    {
        $database = IntegrationDatabase::options();
        $container = ContainerFactory::create(TestConfiguration::create(database: $database));
        $connection = $container->get(PDO::class);

        self::assertSame($connection, $container->get(PDO::class));
        self::assertSame(PDO::ERRMODE_EXCEPTION, $connection->getAttribute(PDO::ATTR_ERRMODE));
        self::assertFalse((bool) $connection->getAttribute(PDO::ATTR_EMULATE_PREPARES));

        $statement = $connection->prepare(
            'SELECT DATABASE() AS db, @@session.time_zone AS tz, @@character_set_connection AS encoding, ? AS title'
        );
        // The emoji requires four UTF-8 bytes and catches connections limited to three.
        $statement->execute(['Čtení 📚']);
        self::assertSame([
            'db' => 'library_test',
            'tz' => '+00:00',
            'encoding' => 'utf8mb4',
            'title' => 'Čtení 📚',
        ], $statement->fetch());
    }
}
