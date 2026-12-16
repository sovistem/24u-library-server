<?php
declare(strict_types=1);

namespace Library\Configuration\Options;

use Library\Configuration\ConfigurationException;
use SensitiveParameter;

/**
 * MariaDB connection settings for the application account.
 */
final readonly class DatabaseOptions
{
    /**
     * @throws ConfigurationException If connection settings are missing or unsupported.
     */
    public function __construct(
        public string $driver,
        public string $host,
        public int $port,
        public string $name,
        public string $username,
        #[SensitiveParameter] private string $password,
        public string $charset
    ) {
        if ($driver !== 'mysql') {
            throw new ConfigurationException('database.driver must be mysql.');
        }

        if (trim($host) === '') {
            throw new ConfigurationException('database.host must not be blank.');
        }

        if ($port < 1 || $port > 65535) {
            throw new ConfigurationException('database.port must be between 1 and 65535.');
        }

        if (trim($name) === '') {
            throw new ConfigurationException('database.name must not be blank.');
        }

        if (trim($username) === '') {
            throw new ConfigurationException('database.username must not be blank.');
        }

        if (trim($password) === '') {
            throw new ConfigurationException('database.password must not be blank.');
        }

        if ($charset !== 'utf8mb4') {
            throw new ConfigurationException('database.charset must be utf8mb4.');
        }
    }

    /**
     * Keep the original password, including any leading or trailing spaces.
     */
    public function password(): string
    {
        return $this->password;
    }

    /** Exclude credentials from debug dumps. */
    public function __debugInfo(): array
    {
        return ['driver' => $this->driver, 'port' => $this->port, 'charset' => $this->charset];
    }
}
