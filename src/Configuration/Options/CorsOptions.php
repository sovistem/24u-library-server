<?php
declare(strict_types=1);

namespace Library\Configuration\Options;

use Library\Configuration\ConfigurationException;

final readonly class CorsOptions
{
    /**
     * @param list<string> $allowedOrigins
     * @param list<string> $allowedMethods
     * @param list<string> $allowedHeaders
     * @param list<string> $exposedHeaders
     */
    public function __construct(
        public bool $enabled,
        public array $allowedOrigins,
        public array $allowedMethods,
        public array $allowedHeaders,
        public array $exposedHeaders,
        public bool $allowCredentials,
        public int $maxAge
    ) {
        if ($maxAge < 0) {
            throw new ConfigurationException('cors.maxAge must be non-negative.');
        }

        $this->validateList('allowedOrigins', $allowedOrigins);
        $this->validateList('allowedMethods', $allowedMethods);
        $this->validateList('allowedHeaders', $allowedHeaders);
        $this->validateList('exposedHeaders', $exposedHeaders);

        if ($enabled && $allowedOrigins === []) {
            throw new ConfigurationException('cors.allowedOrigins is required when CORS is enabled.');
        }
        if ($enabled && $allowedMethods === []) {
            throw new ConfigurationException('cors.allowedMethods is required when CORS is enabled.');
        }
    }

    private function validateList(string $name, array $values): void
    {
        if (!array_is_list($values)) {
            throw new ConfigurationException("cors.$name must be a list.");
        }

        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new ConfigurationException("cors.$name must contain strings.");
            }

            $valid = $name === 'allowedOrigins'
                ? preg_match('~^https?://[^/?#@]+$~D', $value) && filter_var($value, FILTER_VALIDATE_URL)
                : preg_match('/^[A-Za-z0-9-]+$/D', $value);
            if (!$valid) {
                throw new ConfigurationException("cors.$name contains an invalid entry.");
            }
        }
    }
}
