<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Configuration;

use Library\Configuration\ConfigurationException;
use Library\Configuration\Environment;
use PHPUnit\Framework\TestCase;

/**
 * Verify how both parsers handle APP_ENV without reading the process environment.
 */
final class EnvironmentTest extends TestCase
{
    /**
     * An unset variable selects production so development settings require an explicit choice.
     */
    public function testMissingValueDefaultsToProduction(): void
    {
        self::assertSame(Environment::Production, Environment::parse(null));
        self::assertSame(Environment::Production, Environment::tryParse(null));
    }

    /**
     * Both parsers must map each documented APP_ENV value to the same enum case.
     */
    public function testSupportedValuesResolveToTheirEnvironment(): void
    {
        $environments = [
            'development' => Environment::Development,
            'testing' => Environment::Testing,
            'production' => Environment::Production,
        ];

        foreach ($environments as $value => $expected) {
            self::assertSame($expected, Environment::parse($value));
            self::assertSame($expected, Environment::tryParse($value));
        }
    }

    /**
     * An explicitly empty APP_ENV must fail startup instead of selecting the default.
     */
    public function testParseRejectsEmptyValue(): void
    {
        $this->expectException(ConfigurationException::class);

        Environment::parse('');
    }

    /**
     * An unsupported environment must surface as a configuration error during startup.
     */
    public function testParseRejectsUnsupportedEnvironment(): void
    {
        $this->expectException(ConfigurationException::class);

        Environment::parse('sandbox');
    }

    /**
     * Callers can detect invalid settings without catching an exception or accepting a fallback.
     */
    public function testTryParseReturnsNullForInvalidValues(): void
    {
        self::assertNull(Environment::tryParse(''));
        self::assertNull(Environment::tryParse('sandbox'));
    }
}
