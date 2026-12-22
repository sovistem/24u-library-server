<?php
declare(strict_types=1);

namespace Library\Http;

use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpException;
use Throwable;

/** An HTTP error that carries its own public Problem Details code, so the handler never guesses from the URL. */
final class ApiProblemException extends HttpException
{
    public function __construct(
        ServerRequestInterface $request,
        int $status,
        public readonly string $errorCode,
        ?Throwable $previous = null
    ) {
        parent::__construct($request, code: $status, previous: $previous);
    }
}
