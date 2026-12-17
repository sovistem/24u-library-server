<?php
declare(strict_types=1);

namespace Library\Http;

use Library\Auth\SessionService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class AuthenticationMiddleware implements MiddlewareInterface
{
    public const string USER_ID = 'authenticatedUserId';

    public function __construct(private SessionService $sessions)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $access = BearerToken::fromRequest($request);
        if ($access === null) {
            throw new BearerAuthenticationException($request);
        }

        $userId = $this->sessions->userIdForAccess($access);
        if ($userId === null) {
            throw new BearerAuthenticationException($request, invalidToken: true);
        }

        return $handler->handle($request->withAttribute(self::USER_ID, $userId));
    }
}
