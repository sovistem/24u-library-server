<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Configuration;

use Library\Configuration\ConfigurationException;
use Library\Configuration\Options\AppOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verify application settings independently of the selected environment. */
final class AppOptionsTest extends TestCase
{
    /** Environment-specific debug checks belong to the configuration loader. */
    public function testDebugCanBeEnabledForDevelopment(): void
    {
        $options = new AppOptions('Library', true, 'UTC', '0.1.0');

        self::assertTrue($options->debug);
    }

    /** Each invalid value must identify its setting so the operator can correct it. */
    #[DataProvider('invalidSettings')]
    public function testInvalidSettingsAreRejected(string $name, string $timezone, string $version, string $key): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($key);

        new AppOptions($name, false, $timezone, $version);
    }

    /** Isolate blank metadata and a valid timezone outside the UTC contract. */
    public static function invalidSettings(): iterable
    {
        yield 'blank name' => ['  ', 'UTC', '0.1.0', 'app.name'];
        yield 'local time' => ['Library', 'Europe/Prague', '0.1.0', 'app.timezone'];
        yield 'missing version' => ['Library', 'UTC', '', 'app.version'];
    }
}
