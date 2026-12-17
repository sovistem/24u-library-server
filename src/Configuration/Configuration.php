<?php
declare(strict_types=1);

namespace Library\Configuration;

use Library\Configuration\Options\AppOptions;
use Library\Configuration\Options\CorsOptions;
use Library\Configuration\Options\DatabaseOptions;
use Library\Configuration\Options\ImportOptions;
use Library\Configuration\Options\LoggingOptions;
use Library\Configuration\Options\LoginOptions;
use Library\Configuration\Options\SwaggerOptions;
use Library\Configuration\Options\TokenOptions;

/** Validated settings shared by the HTTP and CLI bootstraps. */
final readonly class Configuration
{
    /** @throws ConfigurationException If debug output is enabled in production. */
    public function __construct(
        public Environment $environment,
        public AppOptions $app,
        public DatabaseOptions $database,
        public TokenOptions $tokens,
        public SwaggerOptions $swagger,
        public LoggingOptions $logging,
        public CorsOptions $cors,
        public LoginOptions $login,
        public ImportOptions $import
    ) {
        if ($environment === Environment::Production && $app->debug) {
            throw new ConfigurationException('app.debug must be false in production.');
        }
    }
}
