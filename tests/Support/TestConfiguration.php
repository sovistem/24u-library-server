<?php
declare(strict_types=1);

namespace Library\Tests\Support;

use Library\Configuration\Configuration;
use Library\Configuration\Environment;
use Library\Configuration\Options\AppOptions;
use Library\Configuration\Options\CorsOptions;
use Library\Configuration\Options\DatabaseOptions;
use Library\Configuration\Options\ImportOptions;
use Library\Configuration\Options\LoggingOptions;
use Library\Configuration\Options\LoginOptions;
use Library\Configuration\Options\SwaggerOptions;
use Library\Configuration\Options\TokenOptions;

/** Provide isolated settings for tests that exercise the application container. */
final class TestConfiguration
{
    /** Create fresh instances with synthetic credentials for each container. */
    public static function create(
        bool $swaggerEnabled = false,
        ?LoggingOptions $logging = null,
        ?CorsOptions $cors = null,
        ?DatabaseOptions $database = null,
        ?ImportOptions $import = null
    ): Configuration {
        return new Configuration(
            Environment::Testing,
            new AppOptions('Library', false, 'UTC', '0.1.0'),
            $database ?? new DatabaseOptions('mysql', 'localhost', 3306, 'library_test', 'test_user', 'synthetic', 'utf8mb4'),
            new TokenOptions(32, 900, 28800),
            new SwaggerOptions($swaggerEnabled),
            $logging ?? new LoggingOptions('library', 'warning', 'stderr', 'json', dirname(__DIR__, 2)),
            $cors ?? new CorsOptions(false, [], [], [], [], false, 0),
            new LoginOptions(Environment::Testing, ['https://library.test'], 'library_refresh_token', true, 5, 60, true, 'Lax'),
            $import ?? new ImportOptions(5242880, 1000)
        );
    }
}
