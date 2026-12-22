<?php
declare(strict_types=1);

namespace Library\Configuration\Options;

use Library\Configuration\ConfigurationException;
use Library\Configuration\Environment;

final readonly class LoginOptions
{
    /** @param array<mixed> $trustedOrigins Validated here: comes straight from YAML or the environment. */
    public function __construct(
        Environment $environment,
        public array $trustedOrigins,
        public string $refreshTokenName,
        public bool $secure,
        public int $maxAttempts,
        public int $windowSeconds,
        bool $httpOnly,
        string $sameSite
    ) {
        if (!$httpOnly || $sameSite !== 'Lax' || !preg_match('/^[a-zA-Z0-9_-]+$/D', $refreshTokenName)) {
            throw new ConfigurationException('Invalid auth.cookies settings.');
        }
        if (!$secure && $environment !== Environment::Development) {
            throw new ConfigurationException('auth.cookies.secure is required outside development.');
        }
        if ($maxAttempts < 1 || $windowSeconds < 1) {
            throw new ConfigurationException('auth.rateLimit values must be positive.');
        }
        if (!array_is_list($trustedOrigins)) {
            throw new ConfigurationException('auth.csrf.trustedOrigins must be a list.');
        }
        foreach ($trustedOrigins as $origin) {
            if (!is_string($origin) || !preg_match('~^https?://[^/?#@]+$~D', $origin)
                || !filter_var($origin, FILTER_VALIDATE_URL)
                || ($environment === Environment::Production && !str_starts_with($origin, 'https://'))) {
                throw new ConfigurationException('Invalid auth.csrf.trustedOrigins entry.');
            }
        }
    }
}
