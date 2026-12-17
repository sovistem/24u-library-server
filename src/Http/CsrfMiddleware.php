<?php
declare(strict_types=1);

namespace Library\Http;

use Library\Configuration\Options\LoginOptions;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpForbiddenException;

final readonly class CsrfMiddleware implements MiddlewareInterface
{
    public function __construct(private LoginOptions $options)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->getHeaderLine('X-CSRF-Protection') !== '1' || !$this->trusted($request)) {
            throw new HttpForbiddenException($request);
        }

        return $handler->handle($request);
    }

    private function trusted(ServerRequestInterface $request): bool
    {
        if ($request->hasHeader('Origin')) {
            return in_array($request->getHeaderLine('Origin'), $this->options->trustedOrigins, true);
        }

        $referers = $request->getHeader('Referer');
        if (count($referers) !== 1 || !filter_var($referers[0], FILTER_VALIDATE_URL)) {
            return false;
        }
        // Compare the entire authority, including any explicit port, without trusting Host.
        return preg_match('~^(https?://[^/?#@]+)(?:[/?#]|$)~D', $referers[0], $match) === 1
            && in_array($match[1], $this->options->trustedOrigins, true);
    }
}
