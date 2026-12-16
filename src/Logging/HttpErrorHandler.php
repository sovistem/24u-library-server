<?php
declare(strict_types=1);

namespace Library\Logging;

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

        $problem = [
            'type' => 'about:blank',
            'title' => $response->getReasonPhrase(),
            'status' => $this->statusCode,
            'code' => match ($this->statusCode) {
                404 => 'NOT_FOUND',
                405 => 'METHOD_NOT_ALLOWED',
                500 => 'INTERNAL_SERVER_ERROR',
                default => 'HTTP_' . $this->statusCode,
            },
            'requestId' => $this->request->getAttribute('requestId'),
        ];
        $response->getBody()->write(json_encode($problem, JSON_THROW_ON_ERROR));

        return $response;
    }

    /** Exception messages and request data may contain credentials or user input. */
    protected function writeToErrorLog(): void
    {
        $level = $this->statusCode >= 500 ? LogLevel::ERROR : LogLevel::NOTICE;

        $this->logger->log($level, 'HTTP request failed', [
            ...$this->request->getAttribute('requestLogContext', []),
            'statusCode' => $this->statusCode,
            'exceptionType' => $this->exception::class,
        ]);
    }
}
