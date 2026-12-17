<?php
declare(strict_types=1);

namespace Library\Controllers;

use Library\Books\BookService;
use Library\Http\AuthenticationMiddleware;
use Library\Http\BookImportUpload;
use OpenApi\Spec as OA;
use OpenApi\Spec\Property;
use OpenApi\Spec\Schema;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ImportBooksController
{
    public function __construct(private BookImportUpload $upload, private BookService $books)
    {
    }

    #[OA\Operation\Post(
        path: '/api/books/import',
        operationId: 'importBooks',
        summary: 'Import a version 1 JSON file, skipping invalid and duplicate books',
        tags: ['Books'],
        security: [new OA\Security\Requirement(scheme: 'bearerAuth')],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(
            mediaType: 'multipart/form-data',
            schema: new Schema(type: 'object', required: ['file'], properties: [
                new Property(property: 'file', schema: new Schema(type: 'string', format: 'binary')),
            ])
        )),
        responses: [
            new OA\Response(response: 200, description: 'Committed import summary', content: new OA\MediaType\Json(
                type: 'object',
                required: ['totalItems', 'importedItems', 'duplicateItems', 'invalidItems', 'errors'],
                properties: [
                    new Property(property: 'totalItems', schema: new Schema(type: 'integer', minimum: 0)),
                    new Property(property: 'importedItems', schema: new Schema(type: 'integer', minimum: 0)),
                    new Property(property: 'duplicateItems', schema: new Schema(type: 'integer', minimum: 0)),
                    new Property(property: 'invalidItems', schema: new Schema(type: 'integer', minimum: 0)),
                    new Property(property: 'errors', schema: new Schema(type: 'array', items: new Schema(
                        type: 'object',
                        required: ['index', 'code', 'errors'],
                        properties: [
                            new Property(property: 'index', schema: new Schema(
                                type: 'integer', minimum: 0, description: 'Zero-based position in books'
                            )),
                            new Property(property: 'code', schema: new Schema(type: 'string', enum: ['VALIDATION_FAILED'])),
                            new Property(property: 'errors', schema: new Schema(
                                type: 'object',
                                additionalProperties: new Schema(type: 'array', items: new Schema(type: 'string'))
                            )),
                        ]
                    ))),
                ]
            )),
            new OA\Response(response: 400, description: 'Malformed JSON'),
            new OA\Response(response: 401, description: 'Missing or invalid Bearer access token'),
            new OA\Response(response: 413, description: 'File or request too large'),
            new OA\Response(response: 415, description: 'Expected multipart/form-data'),
            new OA\Response(response: 422, description: 'Invalid upload, envelope or item count'),
            new OA\Response(response: 500, description: 'Import failed'),
            new OA\Response(response: 503, description: 'Import rolled back after a deadlock'),
        ]
    )]
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $batch = $this->upload->validate($request);
        $result = $this->books->import($batch, $request->getAttribute(AuthenticationMiddleware::USER_ID));
        $response->getBody()->write(json_encode($result, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
