<?php
declare(strict_types=1);

namespace Library\Http;

use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpUnauthorizedException;

/** Only resources protected by access tokens should issue a Bearer challenge. */
final class BearerAuthenticationException extends HttpUnauthorizedException
{
    public function __construct(ServerRequestInterface $request, public readonly bool $invalidToken = false)
    {
        parent::__construct($request);
    }
}
