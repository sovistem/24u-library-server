<?php
declare(strict_types=1);

namespace Library\Controllers;

use Library\Http\JsonResponse;
use Library\Books\CatalogQuery;
use Library\Books\CatalogRepository;
use Library\Http\BookId;
use OpenApi\Spec as OA;
use OpenApi\Spec\Parameter\Query;
use OpenApi\Spec\Property;
use OpenApi\Spec\Schema;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

#[Schema(
    schema: 'BookListItem',
    type: 'object',
    required: ['id', 'title', 'author', 'publicationYear', 'rating'],
    properties: [
        new Property(property: 'id', schema: new Schema(type: 'string', format: 'uuid')),
        new Property(property: 'title', schema: new Schema(type: 'string')),
        new Property(property: 'author', schema: new Schema(type: 'object', required: ['givenNames', 'familyName'], properties: [
            new Property(property: 'givenNames', schema: new Schema(type: 'string')),
            new Property(property: 'familyName', schema: new Schema(type: 'string')),
        ])),
        new Property(property: 'publicationYear', schema: new Schema(type: 'integer')),
        new Property(property: 'rating', schema: new Schema(type: ['number', 'null'])),
    ]
)]
#[Schema(
    schema: 'BookDetail',
    allOf: [
        new Schema(ref: '#/components/schemas/BookListItem'),
        new Schema(type: 'object', required: ['annotation', 'createdAt', 'updatedAt'], properties: [
            new Property(property: 'annotation', schema: new Schema(type: ['string', 'null'])),
            new Property(property: 'createdAt', schema: new Schema(type: 'string', format: 'date-time')),
            new Property(property: 'updatedAt', schema: new Schema(type: 'string', format: 'date-time')),
        ]),
    ]
)]
final readonly class CatalogController
{
    public function __construct(private CatalogRepository $catalog)
    {
    }

    #[OA\Operation\Get(
        path: '/api/statistics',
        operationId: 'getStatistics',
        summary: 'Count all books regardless of catalog filters and pagination',
        tags: ['Books'],
        responses: [
            new OA\Response(response: 200, description: 'Public library statistics', content: new OA\MediaType\Json(
                type: 'object',
                required: ['totalBooks'],
                properties: [
                    new Property(property: 'totalBooks', schema: new Schema(type: 'integer', minimum: 0)),
                ]
            )),
        ]
    )]
    public function statistics(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return JsonResponse::write($response, ['totalBooks' => $this->catalog->totalBooks()]);
    }

    #[OA\Operation\Get(
        path: '/api/books',
        operationId: 'listBooks',
        summary: 'Search and page through the public catalog',
        tags: ['Books'],
        parameters: [
            new Query(name: 'page', schema: new Schema(type: 'integer', minimum: 1, default: 1)),
            new Query(name: 'pageSize', schema: new Schema(type: 'integer', minimum: 1, maximum: 100, default: 10)),
            new OA\Parameter(ref: '#/components/parameters/CatalogSearch'),
            new OA\Parameter(ref: '#/components/parameters/CatalogSortBy'),
            new OA\Parameter(ref: '#/components/parameters/CatalogSortDirection'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Matching books', content: new OA\MediaType\Json(
                type: 'object',
                required: ['items', 'pagination'],
                properties: [
                    new Property(property: 'items', schema: new Schema(type: 'array', items: new Schema(
                        ref: '#/components/schemas/BookListItem'
                    ))),
                    new Property(property: 'pagination', schema: new Schema(type: 'object',
                        required: ['page', 'pageSize', 'totalItems', 'totalPages'],
                        properties: [
                            new Property(property: 'page', schema: new Schema(type: 'integer')),
                            new Property(property: 'pageSize', schema: new Schema(type: 'integer')),
                            new Property(property: 'totalItems', schema: new Schema(type: 'integer')),
                            new Property(property: 'totalPages', schema: new Schema(type: 'integer')),
                        ]
                    )),
                ]
            )),
            new OA\Response(response: 422, description: 'Invalid query parameters (VALIDATION_FAILED)'),
        ]
    )]
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $query = CatalogQuery::fromArray($request->getQueryParams());
        return JsonResponse::write($response, $this->catalog->page($query));
    }

    #[OA\Operation\Get(
        path: '/api/books/print',
        operationId: 'printBooks',
        summary: 'Get all matching books in catalog order for browser printing',
        tags: ['Books'],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/CatalogSearch'),
            new OA\Parameter(ref: '#/components/parameters/CatalogSortBy'),
            new OA\Parameter(ref: '#/components/parameters/CatalogSortDirection'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'All matching books without pagination', content: new OA\MediaType\Json(
                type: 'object',
                required: ['items'],
                properties: [
                    new Property(property: 'items', schema: new Schema(type: 'array', items: new Schema(
                        ref: '#/components/schemas/BookListItem'
                    ))),
                ]
            )),
            new OA\Response(response: 422, description: 'Invalid query parameters (VALIDATION_FAILED)'),
        ]
    )]
    public function printList(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $parameters = $request->getQueryParams();
        unset($parameters['page'], $parameters['pageSize']);
        $query = CatalogQuery::fromArray($parameters);
        return JsonResponse::write($response, ['items' => $this->catalog->forPrint($query)]);
    }

    #[OA\Operation\Get(
        path: '/api/books/{id}',
        operationId: 'getBook',
        summary: 'Get a public book detail by UUID v7',
        tags: ['Books'],
        parameters: [
            new OA\Parameter\Path(name: 'id', required: true, schema: new Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Book detail', content: new OA\MediaType\Json(
                schema: new Schema(ref: '#/components/schemas/BookDetail')
            )),
            new OA\Response(response: 404, description: 'Invalid UUID v7 or unknown book (NOT_FOUND)'),
        ]
    )]
    public function detail(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $book = $this->catalog->findById(BookId::fromRoute($request, $args['id']));
        if ($book === null) {
            throw new HttpNotFoundException($request);
        }

        return JsonResponse::write($response, $book);
    }
}
