<?php
declare(strict_types=1);

namespace Library\Controllers;

use Library\Books\BookService;
use Library\Http\AuthenticationMiddleware;
use Library\Http\BookRequest;
use OpenApi\Spec as OA;
use OpenApi\Spec\Schema;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

final readonly class UpdateBookController
{
    public function __construct(private BookRequest $input, private BookService $books)
    {
    }

    #[OA\Operation\Put(
        path: '/api/books/{id}',
        operationId: 'updateBook',
        summary: 'Replace all editable fields of an existing book',
        description: 'Omitted given names become an empty string. Omitted annotation and rating become null.',
        tags: ['Books'],
        security: [new OA\Security\Requirement(scheme: 'bearerAuth')],
        parameters: [
            new OA\Parameter\Path(name: 'id', required: true, schema: new Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(
            schema: new Schema(ref: '#/components/schemas/BookWrite')
        )),
        responses: [
            new OA\Response(response: 200, description: 'Updated book', content: new OA\MediaType\Json(
                schema: new Schema(ref: '#/components/schemas/BookDetail')
            )),
            new OA\Response(response: 400, description: 'Malformed JSON'),
            new OA\Response(response: 401, description: 'Missing or invalid Bearer access token'),
            new OA\Response(response: 404, description: 'Invalid UUID v7 or unknown book (NOT_FOUND)'),
            new OA\Response(response: 409, description: 'Duplicate book (DUPLICATE_BOOK)'),
            new OA\Response(response: 415, description: 'Expected application/json'),
            new OA\Response(response: 422, description: 'Invalid book fields (VALIDATION_FAILED)'),
        ]
    )]
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = BookRequest::id($request, $args['id']);
        $book = $this->books->update(
            $id,
            $this->input->body($request),
            $request->getAttribute(AuthenticationMiddleware::USER_ID)
        );
        if ($book === null) {
            throw new HttpNotFoundException($request);
        }

        $response->getBody()->write(json_encode($book, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
