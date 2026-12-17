<?php
declare(strict_types=1);

namespace Library\Http;

use JsonException;
use Library\Books\BookWrite;
use Library\Books\BookWriteValidator;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpException;
use Slim\Exception\HttpNotFoundException;

final readonly class BookRequest
{
    public function __construct(private BookWriteValidator $validator)
    {
    }

    public static function id(ServerRequestInterface $request, string $id): string
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $id)) {
            throw new HttpNotFoundException($request);
        }

        return $id;
    }

    public function body(ServerRequestInterface $request): BookWrite
    {
        $type = explode(';', $request->getHeaderLine('Content-Type'), 2)[0];
        if (strtolower(trim($type)) !== 'application/json') {
            throw new HttpException($request, code: 415);
        }
        try {
            $input = json_decode((string) $request->getBody(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpBadRequestException($request);
        }

        return $this->validator->validate($input);
    }
}
