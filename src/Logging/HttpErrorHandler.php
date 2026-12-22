<?php
declare(strict_types=1);

namespace Library\Logging;

use Library\Auth\LoginLimitException;
use Library\Auth\LoginUnavailableException;
use Library\Books\DuplicateBookException;
use Library\Books\ExportLimitException;
use Library\Books\ImportDeadlockException;
use Library\Bootstrap\Routes;
use Library\Http\ApiProblemException;
use Library\Http\BearerAuthenticationException;
use Library\Http\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LogLevel;
use Slim\Exception\HttpException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Handlers\ErrorHandler;

/** Render safe Problem Details and log diagnostics separately. */
final class HttpErrorHandler extends ErrorHandler
{
    /** Slim defaults to 200 for OPTIONS, even when the request failed. */
    protected function determineStatusCode(): int
    {
        if ($this->exception instanceof ImportDeadlockException) {
            return 503;
        }
        if ($this->exception instanceof DuplicateBookException) {
            return 409;
        }
        if ($this->exception instanceof ValidationException || $this->exception instanceof ExportLimitException) {
            return 422;
        }

        if ($this->exception instanceof LoginLimitException) {
            return $this->exception->retryAfter === null ? 503 : 429;
        }
        if ($this->exception instanceof LoginUnavailableException) {
            return 503;
        }

        $status = $this->exception instanceof HttpException ? $this->exception->getCode() : 500;

        return $status >= 400 && $status <= 599 ? $status : 500;
    }

    /** Only expose public fields, even in development. */
    protected function respond(): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($this->statusCode)
            ->withHeader('Content-Type', 'application/problem+json');

        if ($this->exception instanceof HttpMethodNotAllowedException) {
            $response = $response->withHeader('Allow', implode(', ', $this->exception->getAllowedMethods()));
        }

        if (str_starts_with($this->request->getUri()->getPath(), Routes::AUTH_PATH . '/')) {
            $response = $response->withHeader('Cache-Control', 'no-store');
        }
        if ($this->exception instanceof BearerAuthenticationException) {
            $challenge = 'Bearer realm="library"';
            if ($this->exception->invalidToken) {
                $challenge .= ', error="invalid_token"';
            }
            $response = $response->withHeader('WWW-Authenticate', $challenge);
        }
        if ($this->exception instanceof LoginLimitException && $this->exception->retryAfter !== null) {
            $response = $response->withHeader('Retry-After', (string) $this->exception->retryAfter);
        }

        $problem = [
            'type' => 'about:blank',
            'title' => $response->getReasonPhrase(),
            'status' => $this->statusCode,
            'code' => $this->errorCode(),
            'requestId' => $this->request->getAttribute(RequestLoggingMiddleware::REQUEST_ID),
        ];
        if ($this->exception instanceof ValidationException) {
            $problem['errors'] = $this->exception->errors;
        }
        $response->getBody()->write(json_encode($problem, JSON_THROW_ON_ERROR));

        return $response;
    }

    /** Specific exceptions name their code; everything else gets the generic code of its status. */
    private function errorCode(): string
    {
        return match (true) {
            $this->exception instanceof ApiProblemException => $this->exception->errorCode,
            $this->exception instanceof DuplicateBookException => 'DUPLICATE_BOOK',
            $this->exception instanceof ExportLimitException => 'EXPORT_LIMIT_EXCEEDED',
            default => match ($this->statusCode) {
                400 => 'INVALID_JSON',
                401 => 'UNAUTHORIZED',
                403 => 'FORBIDDEN',
                404 => 'NOT_FOUND',
                405 => 'METHOD_NOT_ALLOWED',
                413 => 'PAYLOAD_TOO_LARGE',
                415 => 'UNSUPPORTED_MEDIA_TYPE',
                422 => 'VALIDATION_FAILED',
                429 => 'RATE_LIMITED',
                500 => 'INTERNAL_SERVER_ERROR',
                503 => 'SERVICE_UNAVAILABLE',
                default => 'HTTP_' . $this->statusCode,
            },
        };
    }

    /** Exception messages and request data may contain credentials or user input. */
    protected function writeToErrorLog(): void
    {
        $level = $this->statusCode >= 500 ? LogLevel::ERROR : LogLevel::NOTICE;

        $this->logger->log($level, 'HTTP request failed', [
            ...$this->request->getAttribute(RequestLoggingMiddleware::LOG_CONTEXT, []),
            'statusCode' => $this->statusCode,
            'exceptionType' => $this->exception::class,
        ]);
    }
}
