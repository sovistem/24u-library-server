<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Auth;

use DateTimeImmutable;
use Library\Auth\TokenPair;
use Library\Configuration\Options\TokenOptions;
use PHPUnit\Framework\TestCase;

/** Verify the wire format, secret handling and absolute session boundary. */
final class TokenPairTest extends TestCase
{
    /** Independent random values must stay out of JSON and debug dumps. */
    public function testOpaqueTokens(): void
    {
        $now = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $pair = new TokenPair(new TokenOptions(32, 900, 28800), $now, $now->modify('+8 hours'));
        self::assertTrue($pair->access() !== $pair->refresh());
        foreach ([$pair->access(), $pair->refresh()] as $token) {
            self::assertTrue(preg_match('/^[a-f0-9]{64}$/D', $token) === 1);
            self::assertTrue(hash('sha256', $token, true) === TokenPair::digest($token));
            self::assertFalse(str_contains(print_r($pair, true) . json_encode($pair, JSON_THROW_ON_ERROR), $token));
        }
        self::assertEquals($now->modify('+15 minutes'), $pair->accessExpiresAt);
    }

    /** A last-minute rotation must preserve the original deadline down to microseconds. */
    public function testAccessCannotOutliveSession(): void
    {
        $now = new DateTimeImmutable('2026-01-01T07:59:59.999999Z');
        $end = new DateTimeImmutable('2026-01-01T08:00:00Z');
        $pair = new TokenPair(new TokenOptions(32, 900, 28800), $now, $end);
        self::assertEquals($end, $pair->accessExpiresAt);
    }
}
