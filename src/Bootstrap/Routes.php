<?php
declare(strict_types=1);

namespace Library\Bootstrap;

use Library\Configuration\Options\SwaggerOptions;
use Library\Controllers\HealthController;
use Library\Controllers\SwaggerController;
use Slim\Interfaces\RouteCollectorProxyInterface;

/** Register the public HTTP routes on a Slim application or route group. */
final class Routes
{
    /** Map API paths to their controller classes. */
    public static function register(RouteCollectorProxyInterface $routes, SwaggerOptions $swagger): void
    {
        $routes->get('/api/health', HealthController::class);

        if ($swagger->enabled) {
            $routes->get('/api/openapi.json', [SwaggerController::class, 'document']);
            $routes->get('/api/swagger', [SwaggerController::class, 'index']);
            $routes->get('/api/swagger/assets/swagger-ui.css', [SwaggerController::class, 'stylesheet']);
            $routes->get('/api/swagger/assets/swagger-ui-bundle.js', [SwaggerController::class, 'javascript']);
        }
    }
}
