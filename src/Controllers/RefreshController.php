<?php
declare(strict_types=1);

namespace Library\Controllers;

use Library\Auth\SessionService;
use Library\Configuration\Options\LoginOptions;
use Library\Http\TokenResponse;
use OpenApi\Spec as OA;
use OpenApi\Spec\Schema;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpUnauthorizedException;

final readonly class RefreshController
{
    public function __construct(
        private SessionService $sessions,
        private LoginOptions $options
    ) {
    }

    #[OA\Operation\Post(
        path: '/api/auth/refresh',
        operationId: 'refreshSession',
        summary: 'Rotate the refresh cookie and issue a new access token',
        tags: ['Auth'],
        security: [new OA\Security\Requirement(scheme: 'refreshCookie')],
        parameters: [
            new OA\Parameter\Header(name: 'X-CSRF-Protection', required: true, schema: new Schema(type: 'string', enum: ['1'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Access token and rotated HttpOnly refresh cookie',
                content: new OA\MediaType\Json(schema: new Schema(ref: '#/components/schemas/TokenResponse'))),
            new OA\Response(response: 401, description: 'Missing or invalid refresh cookie'),
            new OA\Response(response: 403, description: 'CSRF check failed'),
        ]
    )]
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $token = $request->getCookieParams()[$this->options->refreshTokenName] ?? null;
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new HttpUnauthorizedException($request);
        }

        $pair = $this->sessions->refresh($token);
        if ($pair === null) {
            throw new HttpUnauthorizedException($request);
        }

        return TokenResponse::write($response, $pair, $this->options);
    }
}
