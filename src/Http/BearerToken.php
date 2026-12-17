<?php
declare(strict_types=1);

namespace Library\Http;

use Psr\Http\Message\ServerRequestInterface;

final class BearerToken
{
    public static function fromRequest(ServerRequestInterface $request): ?string
    {
        $headers = $request->getHeader('Authorization');
        if (count($headers) !== 1 || !preg_match('/^Bearer +([a-f0-9]{64})$/iD', $headers[0], $match)) {
            return null;
        }

        return $match[1];
    }
}
