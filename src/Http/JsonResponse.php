<?php
declare(strict_types=1);

namespace Library\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpException;

/** Shared JSON helpers for the HTTP boundary. */
final class JsonResponse
{
    public static function write(ResponseInterface $response, mixed $data, int $status = 200): ResponseInterface
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR));

        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    }

    /** Respond 415 when the media type (ignoring parameters such as charset) differs. */
    public static function requireContentType(ServerRequestInterface $request, string $expected): void
    {
        $type = explode(';', $request->getHeaderLine('Content-Type'), 2)[0];
        if (strtolower(trim($type)) !== $expected) {
            throw new HttpException($request, code: 415);
        }
    }
}
