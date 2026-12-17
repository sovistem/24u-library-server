<?php
declare(strict_types=1);

namespace Library\Controllers;

use Library\Configuration\Options\ImportOptions;
use OpenApi\Spec as OA;
use OpenApi\Spec\Property;
use OpenApi\Spec\Schema;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class CapabilitiesController
{
    public function __construct(private ImportOptions $import)
    {
    }

    #[OA\Operation\Get(
        path: '/api/capabilities',
        operationId: 'getCapabilities',
        summary: 'Get public import limits and export availability',
        tags: ['Books'],
        responses: [
            new OA\Response(response: 200, description: 'Public capabilities', content: new OA\MediaType\Json(
                type: 'object',
                required: ['import', 'export'],
                properties: [
                    new Property(property: 'import', schema: new Schema(
                        type: 'object',
                        required: ['maxFileSizeBytes', 'maxItems'],
                        properties: [
                            new Property(property: 'maxFileSizeBytes', schema: new Schema(
                                type: 'integer', minimum: 1, maximum: ImportOptions::MAX_FILE_SIZE_BYTES
                            )),
                            new Property(property: 'maxItems', schema: new Schema(
                                type: 'integer', minimum: 1, maximum: ImportOptions::MAX_ITEMS
                            )),
                        ]
                    )),
                    new Property(property: 'export', schema: new Schema(
                        type: 'object',
                        required: ['enabled'],
                        properties: [new Property(property: 'enabled', schema: new Schema(type: 'boolean'))]
                    )),
                ]
            )),
        ]
    )]
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $response->getBody()->write(json_encode([
            'import' => [
                'maxFileSizeBytes' => $this->import->maxFileSizeBytes,
                'maxItems' => $this->import->maxItems,
            ],
            'export' => ['enabled' => false],
        ], JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
