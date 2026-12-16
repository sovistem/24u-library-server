<?php
declare(strict_types=1);

namespace Library\Configuration;

/**
 * Application environments supported by APP_ENV.
 */
enum Environment: string
{
    case Development = 'development';
    case Testing = 'testing';
    case Production = 'production';

    /**
     * Resolve APP_ENV at startup, defaulting to production only when unset.
     *
     * @throws ConfigurationException If APP_ENV is empty or unsupported.
     */
    public static function parse(?string $value): self
    {
        return self::tryParse($value)
            ?? throw new ConfigurationException('APP_ENV must be development, testing or production.');
    }

    /**
     * Resolve APP_ENV without throwing for invalid values.
     *
     * @return self|null Production if unset, or null if empty or unsupported.
     */
    public static function tryParse(?string $value): ?self
    {
        if ($value === null) {
            return self::Production;
        }

        return self::tryFrom($value);
    }
}
