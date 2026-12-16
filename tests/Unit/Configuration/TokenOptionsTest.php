<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Configuration;

use Library\Configuration\ConfigurationException;
use Library\Configuration\Options\TokenOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verify token settings against the absolute session and access lifetime limits. */
final class TokenOptionsTest extends TestCase
{
    /** Both lifetime boundaries are inclusive, and access may expire with the session. */
    public function testLifetimeBoundariesAreAccepted(): void
    {
        $minimum = new TokenOptions(32, 1, 1);
        $maximum = new TokenOptions(32, 900, 28800);

        self::assertSame(1, $minimum->accessTokenTtlSeconds);
        self::assertSame(1, $minimum->sessionTtlSeconds);
        self::assertSame(900, $maximum->accessTokenTtlSeconds);
        self::assertSame(28800, $maximum->sessionTtlSeconds);
    }

    /** Configuration errors must identify the offending token setting. */
    #[DataProvider('invalidSettings')]
    public function testInvalidSettingsAreRejected(int $bytes, int $access, int $session, string $key): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('auth.tokens.' . $key);

        new TokenOptions($bytes, $access, $session);
    }

    /** Include individually valid lifetimes that conflict when combined. */
    public static function invalidSettings(): iterable
    {
        yield 'short token' => [31, 900, 28800, 'tokenLengthBytes'];
        yield 'long token' => [33, 900, 28800, 'tokenLengthBytes'];
        yield 'zero access' => [32, 0, 28800, 'accessTokenTtlSeconds'];
        yield 'excessive access' => [32, 901, 28800, 'accessTokenTtlSeconds'];
        yield 'zero session' => [32, 1, 0, 'sessionTtlSeconds'];
        yield 'excessive session' => [32, 900, 28801, 'sessionTtlSeconds'];
        yield 'access outlives session' => [32, 60, 59, 'accessTokenTtlSeconds'];
    }
}
