<?php
declare(strict_types=1);

namespace Library\Http;

use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

/** Validate the {id} route segment; anything that is not a UUID v7 is treated as an unknown book. */
final class BookId
{
    private const string UUID_V7 = '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD';

    public static function fromRoute(ServerRequestInterface $request, string $id): string
    {
        if (!preg_match(self::UUID_V7, $id)) {
            throw new HttpNotFoundException($request);
        }

        return $id;
    }
}
