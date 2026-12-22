<?php
declare(strict_types=1);

namespace Library\Controllers;

use Library\Auth\SessionService;
use Library\Configuration\Options\LoginOptions;
use Library\Http\ApiProblemException;
use Library\Http\BearerToken;
use Library\Http\TokenResponse;
use OpenApi\Spec as OA;
use OpenApi\Spec\Schema;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class LogoutController
{
    public function __construct(
        private SessionService $sessions,
        private LoginOptions $options
    ) {
    }

    #[OA\Operation\Post(
        path: '/api/auth/logout',
        operationId: 'logout',
        summary: 'End the current session and clear its refresh cookie',
        description: 'Bearer is used only when the cookie is absent. Repeated logout also returns 204.',
        tags: ['Auth'],
        security: [
            new OA\Security\Requirement(scheme: 'refreshCookie'),
            new OA\Security\Requirement(scheme: 'bearerAuth'),
            new OA\Security\Requirement(),
        ],
        parameters: [
            new OA\Parameter\Header(name: 'X-CSRF-Protection', required: true, schema: new Schema(type: 'string', enum: ['1'])),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Signed out, refresh cookie cleared'),
            new OA\Response(response: 403, description: 'CSRF check failed'),
            new OA\Response(response: 409, description: 'Cookie and Bearer identify different active sessions'),
        ]
    )]
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $cookie = $request->getCookieParams()[$this->options->refreshTokenName] ?? null;
        // A malformed cookie is still present and must not trigger Bearer fallback.
        $refresh = is_string($cookie) || $cookie === null ? $cookie : '';
        if (!$this->sessions->logout($refresh, BearerToken::fromRequest($request))) {
            throw new ApiProblemException($request, 409, 'AUTH_SESSION_CONFLICT');
        }

        return TokenResponse::clear($response, $this->options);
    }
}
