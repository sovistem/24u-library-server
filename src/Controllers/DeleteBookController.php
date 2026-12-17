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

final readonly class DeleteBookController
{
    public function __construct(private BookService $books)
    {
    }

    #[OA\Operation\Delete(
        path: '/api/books/{id}',
        operationId: 'deleteBook',
        summary: 'Permanently delete a book',
        tags: ['Books'],
        security: [new OA\Security\Requirement(scheme: 'bearerAuth')],
        parameters: [
            new OA\Parameter\Path(name: 'id', required: true, schema: new Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Book deleted'),
            new OA\Response(response: 401, description: 'Missing or invalid Bearer access token'),
            new OA\Response(response: 404, description: 'Invalid UUID v7 or unknown book (NOT_FOUND)'),
        ]
    )]
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = BookRequest::id($request, $args['id']);
        if (!$this->books->delete($id, $request->getAttribute(AuthenticationMiddleware::USER_ID))) {
            throw new HttpNotFoundException($request);
        }

        return $response->withStatus(204);
    }
}
