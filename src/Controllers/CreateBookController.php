<?php
declare(strict_types=1);

namespace Library\Controllers;

use Library\Books\BookService;
use Library\Http\AuthenticationMiddleware;
use Library\Http\BookRequest;
use OpenApi\Spec as OA;
use OpenApi\Spec\Property;
use OpenApi\Spec\Schema;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

#[Schema(
    schema: 'BookWrite',
    type: 'object',
    required: ['title', 'author', 'publicationYear'],
    additionalProperties: false,
    properties: [
        new Property(property: 'title', schema: new Schema(type: 'string', minLength: 1, maxLength: 255, pattern: '\S')),
        new Property(property: 'author', schema: new Schema(
            type: 'object',
            required: ['familyName'],
            additionalProperties: false,
            properties: [
                new Property(property: 'givenNames', schema: new Schema(type: ['string', 'null'], maxLength: 255)),
                new Property(property: 'familyName', schema: new Schema(
                    type: 'string', minLength: 1, maxLength: 255, pattern: '\S'
                )),
            ]
        )),
        new Property(property: 'publicationYear', schema: new Schema(
            type: 'integer', minimum: 1, description: 'Integer without a decimal point, up to the current UTC year.'
        )),
        new Property(property: 'annotation', schema: new Schema(type: ['string', 'null'], maxLength: 10000)),
        new Property(property: 'rating', schema: new Schema(
            type: ['number', 'null'], minimum: 0.5, maximum: 5, multipleOf: 0.5
        )),
    ]
)]
final readonly class CreateBookController
{
    public function __construct(private BookRequest $input, private BookService $books)
    {
    }

    #[OA\Operation\Post(
        path: '/api/books',
        operationId: 'createBook',
        summary: 'Add a book to the catalog',
        tags: ['Books'],
        security: [new OA\Security\Requirement(scheme: 'bearerAuth')],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(
            schema: new Schema(ref: '#/components/schemas/BookWrite')
        )),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Created book',
                headers: [new OA\Header(header: 'Location', required: true, schema: new Schema(type: 'string'))],
                content: new OA\MediaType\Json(schema: new Schema(ref: '#/components/schemas/BookDetail'))
            ),
            new OA\Response(response: 400, description: 'Malformed JSON'),
            new OA\Response(response: 401, description: 'Missing or invalid Bearer access token'),
            new OA\Response(response: 409, description: 'Duplicate book (DUPLICATE_BOOK)'),
            new OA\Response(response: 415, description: 'Expected application/json'),
            new OA\Response(response: 422, description: 'Invalid book fields (VALIDATION_FAILED)'),
        ]
    )]
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $book = $this->books->create(
            $this->input->body($request),
            $request->getAttribute(AuthenticationMiddleware::USER_ID)
        );
        $response->getBody()->write(json_encode($book, JSON_THROW_ON_ERROR));

        return $response->withStatus(201)
            ->withHeader('Location', '/api/books/' . $book['id'])
            ->withHeader('Content-Type', 'application/json');
    }
}
