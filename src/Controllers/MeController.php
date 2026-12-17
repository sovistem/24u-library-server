<?php
declare(strict_types=1);

namespace Library\Controllers;

use Library\Http\AuthenticationMiddleware;
use Library\Http\BearerAuthenticationException;
use Library\Users\AdminRepository;
use OpenApi\Spec as OA;
use OpenApi\Spec\Property;
use OpenApi\Spec\Schema;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

#[OA\Security\Scheme(component: 'bearerAuth', type: 'http', scheme: 'bearer', bearerFormat: 'opaque')]
final readonly class MeController
{
    public function __construct(private AdminRepository $admins)
    {
    }

    #[OA\Operation\Get(
        path: '/api/auth/me',
        operationId: 'getCurrentUser',
        summary: 'Get the authenticated user',
        tags: ['Auth'],
        security: [new OA\Security\Requirement(scheme: 'bearerAuth')],
        responses: [
            new OA\Response(response: 200, description: 'Current user', content: new OA\MediaType\Json(
                type: 'object',
                required: ['id', 'username', 'givenNames', 'familyName'],
                properties: [
                    new Property(property: 'id', schema: new Schema(type: 'string', format: 'uuid')),
                    new Property(property: 'username', schema: new Schema(type: 'string')),
                    new Property(property: 'givenNames', schema: new Schema(type: 'string')),
                    new Property(property: 'familyName', schema: new Schema(type: 'string')),
                ]
            )),
            new OA\Response(response: 401, description: 'Missing or invalid Bearer access token'),
        ]
    )]
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $id = $request->getAttribute(AuthenticationMiddleware::USER_ID);
        $user = is_string($id) ? $this->admins->profile($id) : null;
        if ($user === null) {
            throw new BearerAuthenticationException($request, invalidToken: true);
        }

        $response->getBody()->write(json_encode($user, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store');
    }
}
