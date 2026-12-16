<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Configuration;

use Library\Configuration\ConfigurationException;
use Library\Configuration\Options\DatabaseOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Validate MariaDB settings with synthetic credentials and no database connection. */
final class DatabaseOptionsTest extends TestCase
{
    private const array SETTINGS = [
        'driver' => 'mysql',
        'host' => 'mariadb',
        'port' => 3306,
        'name' => 'library_test',
        'username' => 'test_user',
        'password' => ' synthetic test value ',
        'charset' => 'utf8mb4',
    ];

    /** Accept both endpoints of the usable TCP port range. */
    public function testPortBoundariesAreAccepted(): void
    {
        foreach ([1, 65535] as $port) {
            $settings = self::SETTINGS;
            $settings['port'] = $port;

            self::assertSame($port, (new DatabaseOptions(...$settings))->port);
        }
    }

    /** Preserve password whitespace for PDO while keeping it out of JSON and debug output. */
    public function testPasswordIsPreservedAndExcludedFromDiagnostics(): void
    {
        $options = new DatabaseOptions(...self::SETTINGS);

        self::assertSame(self::SETTINGS['password'], $options->password());
        self::assertStringNotContainsString('synthetic test value', json_encode($options, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('synthetic test value', print_r($options, true));
    }

    /** Invalid settings must identify the key without exposing the supplied value. */
    #[DataProvider('invalidSettings')]
    public function testInvalidSettingsAreRejected(string $key, string|int $value): void
    {
        $settings = self::SETTINGS;
        $settings[$key] = $value;

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('database.' . $key);

        new DatabaseOptions(...$settings);
    }

    /** Change one setting at a time to isolate each validation rule. */
    public static function invalidSettings(): iterable
    {
        yield 'unsupported driver' => ['driver', 'sqlite'];
        yield 'blank host' => ['host', ' '];
        yield 'zero port' => ['port', 0];
        yield 'port overflow' => ['port', 65536];
        yield 'missing database' => ['name', ''];
        yield 'blank username' => ['username', ' '];
        yield 'missing password' => ['password', ''];
        yield 'blank password' => ['password', '   '];
        yield 'unsupported charset' => ['charset', 'latin1'];
    }
}
