<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Logging;

use Library\Auth\LoginUnavailableException;
use Library\Http\ApiProblemException;
use Library\Logging\HttpErrorHandler;
use PDOException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\CallableResolver;
use Slim\Exception\HttpUnauthorizedException;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Throwable;

/** Verify that public error codes come from exception types, not from the request path. */
final class HttpErrorHandlerTest extends TestCase
{
    /** An explicit code wins even on a path that used to imply a different one. */
    public function testApiProblemCodeIsUsedVerbatim(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/books');
        $problem = $this->render(new ApiProblemException($request, 409, 'AUTH_SESSION_CONFLICT'), '/api/books');

        self::assertSame([409, 'AUTH_SESSION_CONFLICT'], [$problem['status'], $problem['code']]);
    }

    /** A database failure during login must fail closed as 503, never as 401 or 500. */
    public function testLoginUnavailableIsServiceUnavailable(): void
    {
        $problem = $this->render(new LoginUnavailableException(new PDOException('down')), '/api/auth/login');

        self::assertSame([503, 'SERVICE_UNAVAILABLE'], [$problem['status'], $problem['code']]);
    }

    /** A plain 401 elsewhere keeps the generic code. */
    public function testGenericStatusCode(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/auth/login');
        $problem = $this->render(new HttpUnauthorizedException($request), '/api/auth/login');

        self::assertSame('UNAUTHORIZED', $problem['code']);
    }

    /** @return array<string, mixed> */
    private function render(Throwable $exception, string $path): array
    {
        $handler = new HttpErrorHandler(new CallableResolver(), new ResponseFactory(), new NullLogger());
        $request = (new ServerRequestFactory())->createServerRequest('POST', $path);
        $response = $handler($request, $exception, false, false, false);

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
