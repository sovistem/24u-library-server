<?php
declare(strict_types=1);

namespace Library\Bootstrap;

use Library\Configuration\Options\SwaggerOptions;
use Library\Controllers\CapabilitiesController;
use Library\Controllers\CatalogController;
use Library\Controllers\CreateBookController;
use Library\Controllers\DeleteBookController;
use Library\Controllers\ExportBooksController;
use Library\Controllers\HealthController;
use Library\Controllers\ImportBooksController;
use Library\Controllers\LoginController;
use Library\Controllers\LogoutController;
use Library\Controllers\MeController;
use Library\Controllers\RefreshController;
use Library\Controllers\SwaggerController;
use Library\Controllers\UpdateBookController;
use Library\Http\AuthenticationMiddleware;
use Library\Http\CsrfMiddleware;
use Slim\Interfaces\RouteCollectorProxyInterface;

/** Register the HTTP routes on a Slim application or route group. */
final class Routes
{
    /** Map API paths to their controller classes. */
    public static function register(RouteCollectorProxyInterface $routes, SwaggerOptions $swagger): void
    {
        $routes->get('/api/health', HealthController::class);
        $routes->get('/api/capabilities', CapabilitiesController::class);
        $routes->get('/api/statistics', [CatalogController::class, 'statistics']);

        $routes->get('/api/books', CatalogController::class);
        $routes->post('/api/books', CreateBookController::class)->add(AuthenticationMiddleware::class);
        $routes->get('/api/books/print', [CatalogController::class, 'printList']);
        $routes->post('/api/books/import', ImportBooksController::class)->add(AuthenticationMiddleware::class);
        $routes->get('/api/books/export', ExportBooksController::class)->add(AuthenticationMiddleware::class);
        $routes->get('/api/books/{id}', [CatalogController::class, 'detail']);
        $routes->put('/api/books/{id}', UpdateBookController::class)->add(AuthenticationMiddleware::class);
        $routes->delete('/api/books/{id}', DeleteBookController::class)->add(AuthenticationMiddleware::class);

        $routes->post('/api/auth/login', LoginController::class)->add(CsrfMiddleware::class);
        $routes->post('/api/auth/refresh', RefreshController::class)->add(CsrfMiddleware::class);
        $routes->post('/api/auth/logout', LogoutController::class)->add(CsrfMiddleware::class);
        $routes->get('/api/auth/me', MeController::class)->add(AuthenticationMiddleware::class);

        if ($swagger->enabled) {
            $routes->get('/api/openapi.json', [SwaggerController::class, 'document']);
            $routes->get('/api/swagger', [SwaggerController::class, 'index']);
            $routes->get('/api/swagger/assets/swagger-ui.css', [SwaggerController::class, 'stylesheet']);
            $routes->get('/api/swagger/assets/swagger-ui-bundle.js', [SwaggerController::class, 'javascript']);
        }
    }
}
