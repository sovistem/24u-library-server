<?php
declare(strict_types=1);

namespace Library\Bootstrap;

use Library\Configuration\Configuration;
use Library\Configuration\ConfigurationLoader;
use Library\Http\CorsMiddleware;
use Library\Logging\HttpErrorHandler;
use Library\Logging\RequestLoggingMiddleware;
use Psr\Log\LoggerInterface;
use Slim\App;
use Slim\Factory\AppFactory;

/** Assemble the HTTP application without dispatching a request. */
final class ApplicationFactory
{
    /** Load and validate settings before building the HTTP pipeline. */
    public static function create(string $projectRoot): App
    {
        $configuration = (new ConfigurationLoader($projectRoot))->load();

        return self::fromConfiguration($configuration);
    }

    /** Use the same container, routes and middleware with isolated test settings. */
    public static function fromConfiguration(Configuration $configuration): App
    {
        $container = ContainerFactory::create($configuration);
        $app = AppFactory::create(container: $container);

        Routes::register($app, $configuration->swagger);
        $app->addRoutingMiddleware();

        // Slim runs the last middleware first, so routing errors are handled too.
        $errors = $app->addErrorMiddleware(
            displayErrorDetails: false,
            logErrors: true,
            logErrorDetails: false
        );
        $handler = new HttpErrorHandler(
            $app->getCallableResolver(),
            $app->getResponseFactory(),
            $container->get(LoggerInterface::class)
        );
        $handler->forceContentType('application/problem+json');
        $errors->setDefaultErrorHandler($handler);

        // CORS wraps rendered errors. Request logging also covers preflight responses.
        if ($configuration->cors->enabled) {
            $app->add(new CorsMiddleware($configuration->cors, $app->getResponseFactory()));
        }

        $app->add($container->get(RequestLoggingMiddleware::class));

        return $app;
    }
}
