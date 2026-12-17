<?php
declare(strict_types=1);

namespace Library\Controllers;

use JsonException;
use Library\Auth\LoginInput;
use Library\Auth\LoginService;
use Library\Configuration\Options\LoginOptions;
use Library\Http\TokenResponse;
use OpenApi\Spec as OA;
use OpenApi\Spec\Property;
use OpenApi\Spec\Schema;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpException;
use Slim\Exception\HttpUnauthorizedException;

final readonly class LoginController
{
    public function __construct(
        private LoginService $login,
        private LoginOptions $options
    ) {
    }

    #[OA\Operation\Post(
        path: '/api/auth/login',
        operationId: 'login',
        summary: 'Start a session from a trusted browser origin',
        tags: ['Auth'],
        parameters: [
            new OA\Parameter\Header(name: 'X-CSRF-Protection', required: true, schema: new Schema(type: 'string', enum: ['1'])),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(
            type: 'object',
            required: ['username', 'password'],
            properties: [
                new Property(property: 'username', schema: new Schema(type: 'string', minLength: 1, maxLength: 100)),
                new Property(property: 'password', schema: new Schema(type: 'string', format: 'password', minLength: 1)),
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Access token and HttpOnly refresh cookie',
                content: new OA\MediaType\Json(schema: new Schema(ref: '#/components/schemas/TokenResponse'))),
            new OA\Response(response: 400, description: 'Malformed JSON'),
            new OA\Response(response: 401, description: 'Login failed'),
            new OA\Response(response: 403, description: 'CSRF check failed'),
            new OA\Response(response: 415, description: 'Expected application/json'),
            new OA\Response(response: 422, description: 'Invalid login fields'),
            new OA\Response(response: 429, description: 'Too many attempts. Retry-After gives the delay in seconds.'),
            new OA\Response(response: 503, description: 'Login unavailable'),
        ]
    )]
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $type = explode(';', $request->getHeaderLine('Content-Type'), 2)[0];
        if (strtolower(trim($type)) !== 'application/json') {
            throw new HttpException($request, code: 415);
        }
        try {
            $input = LoginInput::fromJson((string) $request->getBody());
        } catch (JsonException) {
            throw new HttpBadRequestException($request);
        }

        $previous = $request->getCookieParams()[$this->options->refreshTokenName] ?? null;
        $pair = $this->login->login(
            $input->username,
            $input->password->getValue(),
            $request->getServerParams()['REMOTE_ADDR'] ?? '',
            is_string($previous) ? $previous : null
        );
        if ($pair === null) {
            throw new HttpUnauthorizedException($request);
        }

        return TokenResponse::write($response, $pair, $this->options);
    }
}
