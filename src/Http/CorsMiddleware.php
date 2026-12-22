<?php
declare(strict_types=1);

namespace Library\Http;

use Library\Bootstrap\Routes;
use Library\Configuration\Options\CorsOptions;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class CorsMiddleware implements MiddlewareInterface
{
    public function __construct(
        private CorsOptions $options,
        private ResponseFactoryInterface $responses
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $origin = $request->getHeaderLine('Origin');
        $preflight = $request->getMethod() === 'OPTIONS'
            && $origin !== ''
            && $request->hasHeader('Access-Control-Request-Method');

        if ($preflight) {
            // A preflight never invokes the route, even when no permission is granted.
            $response = $this->responses->createResponse(204)
                ->withHeader('Vary', 'Access-Control-Request-Method, Access-Control-Request-Headers');
            if (str_starts_with($request->getUri()->getPath(), Routes::AUTH_PATH . '/')) {
                $response = $response->withHeader('Cache-Control', 'no-store');
            }
            $method = $request->getHeaderLine('Access-Control-Request-Method');
        } else {
            $response = $handler->handle($request);
            $method = $request->getMethod();
        }

        $response = $response->withAddedHeader('Vary', 'Origin');
        if (!in_array($origin, $this->options->allowedOrigins, true)
            || !in_array($method, $this->options->allowedMethods, true)
            || ($preflight && !$this->allowsHeaders($request))) {
            return $response;
        }

        $response = $response->withHeader('Access-Control-Allow-Origin', $origin);
        if ($this->options->allowCredentials) {
            $response = $response->withHeader('Access-Control-Allow-Credentials', 'true');
        }

        if ($preflight) {
            $response = $response
                ->withHeader('Access-Control-Allow-Methods', implode(', ', $this->options->allowedMethods))
                ->withHeader('Access-Control-Max-Age', (string) $this->options->maxAge);
            if ($this->options->allowedHeaders !== []) {
                $response = $response->withHeader(
                    'Access-Control-Allow-Headers',
                    implode(', ', $this->options->allowedHeaders)
                );
            }
        } elseif ($this->options->exposedHeaders !== []) {
            $response = $response->withHeader(
                'Access-Control-Expose-Headers',
                implode(', ', $this->options->exposedHeaders)
            );
        }

        return $response;
    }

    private function allowsHeaders(ServerRequestInterface $request): bool
    {
        if (!$request->hasHeader('Access-Control-Request-Headers')) {
            return true;
        }

        $allowed = array_map('strtolower', $this->options->allowedHeaders);
        foreach (explode(',', $request->getHeaderLine('Access-Control-Request-Headers')) as $name) {
            if (!in_array(strtolower(trim($name)), $allowed, true)) {
                return false;
            }
        }

        return true;
    }
}
