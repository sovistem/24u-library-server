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
    /** Also the refresh-cookie Path, so the browser sends the cookie only to these routes. */
    public const string AUTH_PATH = '/api/auth';
    public const string BOOKS_PATH = '/api/books';

    /** Map API paths to their controller classes. */
    public static function register(RouteCollectorProxyInterface $routes, SwaggerOptions $swagger): void
    {
        $routes->get('/api/health', HealthController::class);
        $routes->get('/api/capabilities', CapabilitiesController::class);
        $routes->get('/api/statistics', [CatalogController::class, 'statistics']);

        $routes->get(self::BOOKS_PATH, CatalogController::class);
        $routes->post(self::BOOKS_PATH, CreateBookController::class)->add(AuthenticationMiddleware::class);
        $routes->get(self::BOOKS_PATH . '/print', [CatalogController::class, 'printList']);
        $routes->post(self::BOOKS_PATH . '/import', ImportBooksController::class)->add(AuthenticationMiddleware::class);
        $routes->get(self::BOOKS_PATH . '/export', ExportBooksController::class)->add(AuthenticationMiddleware::class);
        $routes->get(self::BOOKS_PATH . '/{id}', [CatalogController::class, 'detail']);
        $routes->put(self::BOOKS_PATH . '/{id}', UpdateBookController::class)->add(AuthenticationMiddleware::class);
        $routes->delete(self::BOOKS_PATH . '/{id}', DeleteBookController::class)->add(AuthenticationMiddleware::class);

        $routes->post(self::AUTH_PATH . '/login', LoginController::class)->add(CsrfMiddleware::class);
        $routes->post(self::AUTH_PATH . '/refresh', RefreshController::class)->add(CsrfMiddleware::class);
        $routes->post(self::AUTH_PATH . '/logout', LogoutController::class)->add(CsrfMiddleware::class);
        $routes->get(self::AUTH_PATH . '/me', MeController::class)->add(AuthenticationMiddleware::class);

        if ($swagger->enabled) {
            $routes->get('/api/openapi.json', [SwaggerController::class, 'document']);
            $routes->get('/api/swagger', [SwaggerController::class, 'index']);
            $routes->get('/api/swagger/assets/swagger-ui.css', [SwaggerController::class, 'stylesheet']);
            $routes->get('/api/swagger/assets/swagger-ui-bundle.js', [SwaggerController::class, 'javascript']);
        }
    }
}
