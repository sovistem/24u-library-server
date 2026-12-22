<?php
declare(strict_types=1);

namespace Library\Http;

use JsonException;
use Library\Books\BookWrite;
use Library\Books\BookWriteValidator;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpBadRequestException;

final readonly class BookRequest
{
    public function __construct(private BookWriteValidator $validator)
    {
    }

    public function body(ServerRequestInterface $request): BookWrite
    {
        JsonResponse::requireContentType($request, 'application/json');
        try {
            $input = json_decode((string) $request->getBody(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpBadRequestException($request);
        }

        return $this->validator->validate($input);
    }
}
