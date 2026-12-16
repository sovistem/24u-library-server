<?php
declare(strict_types=1);

namespace Library\Configuration\Options;

use Library\Configuration\ConfigurationException;

/**
 * Application metadata and runtime settings shared by HTTP and CLI.
 */
final readonly class AppOptions
{
    /**
     * @throws ConfigurationException If metadata is blank or the timezone is not UTC.
     */
    public function __construct(
        public string $name,
        public bool $debug,
        public string $timezone,
        public string $version
    ) {
        if (trim($name) === '') {
            throw new ConfigurationException('app.name must not be blank.');
        }

        if ($timezone !== 'UTC') {
            throw new ConfigurationException('app.timezone must be UTC.');
        }

        if (trim($version) === '') {
            throw new ConfigurationException('app.version must not be blank.');
        }
    }
}
