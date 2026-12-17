<?php
declare(strict_types=1);

namespace Library\Bootstrap;

use DI\ContainerBuilder;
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
use Library\Database\PdoFactory;
use Library\Logging\LoggerFactory;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

use function DI\factory;

/** Build a PHP-DI container from the configuration validated by the HTTP or CLI bootstrap. */
final class ContainerFactory
{
    /** Share the existing options so consumers can request just the settings they need. */
    public static function create(Configuration $configuration): ContainerInterface
    {
        $builder = new ContainerBuilder();
        $builder->addDefinitions([
            Configuration::class => $configuration,
            Environment::class => $configuration->environment,
            AppOptions::class => $configuration->app,
            CorsOptions::class => $configuration->cors,
            DatabaseOptions::class => $configuration->database,
            ImportOptions::class => $configuration->import,
            LoginOptions::class => $configuration->login,
            TokenOptions::class => $configuration->tokens,
            SwaggerOptions::class => $configuration->swagger,
            LoggingOptions::class => $configuration->logging,
            PDO::class => factory([PdoFactory::class, 'create']),
            LoggerInterface::class => factory([LoggerFactory::class, 'create']),
        ]);

        return $builder->build();
    }
}
