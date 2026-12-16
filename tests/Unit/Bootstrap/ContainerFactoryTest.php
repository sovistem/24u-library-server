<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Bootstrap;

use Library\Bootstrap\ContainerFactory;
use Library\Configuration\Configuration;
use Library\Configuration\Environment;
use Library\Configuration\Options\AppOptions;
use Library\Configuration\Options\DatabaseOptions;
use Library\Configuration\Options\LoggingOptions;
use Library\Configuration\Options\SwaggerOptions;
use Library\Configuration\Options\TokenOptions;
use Library\Tests\Support\TestConfiguration;
use PHPUnit\Framework\TestCase;

/** Verify container registrations without reading local settings or opening a connection. */
final class ContainerFactoryTest extends TestCase
{
    /** Every registration must return the exact instance validated before the container was built. */
    public function testContainerSharesValidatedConfigurationAndOptions(): void
    {
        $configuration = TestConfiguration::create();
        $container = ContainerFactory::create($configuration);

        self::assertSame($configuration, $container->get(Configuration::class));
        self::assertSame($configuration->environment, $container->get(Environment::class));
        self::assertSame($configuration->app, $container->get(AppOptions::class));
        self::assertSame($configuration->database, $container->get(DatabaseOptions::class));
        self::assertSame($configuration->swagger, $container->get(SwaggerOptions::class));
        self::assertSame($configuration->logging, $container->get(LoggingOptions::class));
        self::assertSame($configuration->tokens, $container->get(TokenOptions::class));
    }

    /** PHP-DI must inject options into an unregistered consumer without sharing them across containers. */
    public function testAutowiringRespectsContainerBoundaries(): void
    {
        $first = TestConfiguration::create();
        $second = TestConfiguration::create();
        $firstContainer = ContainerFactory::create($first);
        $secondContainer = ContainerFactory::create($second);

        self::assertSame($first->app, $firstContainer->get(AppOptionsConsumer::class)->options);
        self::assertSame($second->app, $secondContainer->get(AppOptionsConsumer::class)->options);
    }
}
