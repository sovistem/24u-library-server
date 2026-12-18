<?php
declare(strict_types=1);

namespace Library\Controllers;

use Library\Books\BookExporter;
use Library\Books\CatalogQuery;
use OpenApi\Spec as OA;
use OpenApi\Spec\Parameter\Query;
use OpenApi\Spec\Schema;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ExportBooksController
{
    public const string FILE_NAME = 'books.json';

    public function __construct(private BookExporter $exporter)
    {
    }

    #[OA\Operation\Get(
        path: '/api/books/export',
        operationId: 'exportBooks',
        summary: 'Download matching books as a version 1 JSON file that can be imported again',
        tags: ['Books'],
        security: [new OA\Security\Requirement(scheme: 'bearerAuth')],
        parameters: [
            new Query(name: 'search', schema: new Schema(type: 'string', maxLength: 255)),
            new Query(name: 'sortBy', schema: new Schema(type: 'string', enum: ['title', 'author', 'publicationYear'], default: 'title')),
            new Query(name: 'sortDirection', schema: new Schema(type: 'string', enum: ['asc', 'desc'], default: 'asc')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Attachment books.json in the import format', content: new OA\MediaType(
                mediaType: 'application/octet-stream',
                schema: new Schema(type: 'string', format: 'binary')
            )),
            new OA\Response(response: 401, description: 'Missing or invalid Bearer access token'),
            new OA\Response(response: 422, description: 'Invalid query parameters (VALIDATION_FAILED) or too many books or bytes for a re-import (EXPORT_LIMIT_EXCEEDED)'),
        ]
    )]
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        // Same filter and order as the catalog, without paging (like the print list).
        $parameters = $request->getQueryParams();
        unset($parameters['page'], $parameters['pageSize']);
        $response->getBody()->write($this->exporter->export(CatalogQuery::fromArray($parameters)));

        return $response
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Disposition', 'attachment; filename="' . self::FILE_NAME . '"')
            ->withHeader('Cache-Control', 'no-store');
    }
}
