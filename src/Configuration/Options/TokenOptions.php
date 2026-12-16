<?php
declare(strict_types=1);

namespace Library\Configuration\Options;

use Library\Configuration\ConfigurationException;

/**
 * Token size and lifetime limits for an authenticated session.
 */
final readonly class TokenOptions
{
    private const int TOKEN_LENGTH_BYTES = 32;
    private const int MAX_ACCESS_TOKEN_TTL_SECONDS = 900;
    private const int MAX_SESSION_TTL_SECONDS = 28800;

    /**
     * @throws ConfigurationException If token size or lifetimes violate the authentication policy.
     */
    public function __construct(
        public int $tokenLengthBytes,
        public int $accessTokenTtlSeconds,
        public int $sessionTtlSeconds
    ) {
        if ($tokenLengthBytes !== self::TOKEN_LENGTH_BYTES) {
            throw new ConfigurationException('auth.tokens.tokenLengthBytes must be 32.');
        }

        if ($accessTokenTtlSeconds < 1 || $accessTokenTtlSeconds > self::MAX_ACCESS_TOKEN_TTL_SECONDS) {
            throw new ConfigurationException('auth.tokens.accessTokenTtlSeconds must be between 1 and 900.');
        }

        if ($sessionTtlSeconds < 1 || $sessionTtlSeconds > self::MAX_SESSION_TTL_SECONDS) {
            throw new ConfigurationException('auth.tokens.sessionTtlSeconds must be between 1 and 28800.');
        }

        if ($accessTokenTtlSeconds > $sessionTtlSeconds) {
            throw new ConfigurationException('auth.tokens.accessTokenTtlSeconds must not exceed sessionTtlSeconds.');
        }
    }
}
