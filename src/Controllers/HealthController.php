<?php
declare(strict_types=1);

namespace Library\Controllers;

use Library\Http\JsonResponse;
use OpenApi\Spec as OA;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Report HTTP availability without contacting the database. */
final class HealthController
{
    /** Return the public health response without exposing configuration details. */
    #[OA\Operation\Get(
        path: '/api/health',
        operationId: 'getHealth',
        summary: 'Check API availability',
        tags: ['Health'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The API is available.',
                content: new OA\MediaType\Json(
                    type: 'object',
                    properties: [
                        new OA\Property(
                            property: 'status',
                            schema: new OA\Schema(type: 'string', enum: ['ok'], example: 'ok')
                        )
                    ],
                    required: ['status']
                )
            )
        ]
    )]
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return JsonResponse::write($response, ['status' => 'ok']);
    }
}
