<?php
declare(strict_types=1);

namespace Library\Logging;

use Library\Configuration\Options\LoggingOptions;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;

final readonly class RequestLoggingMiddleware implements MiddlewareInterface
{
    public const string REQUEST_ID = 'requestId';
    public const string LOG_CONTEXT = 'requestLogContext';

    public function __construct(
        private LoggingOptions $options,
        private LoggerInterface $logger
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $startedAt = hrtime(true);
        $requestId = Uuid::uuid7()->toString();
        $context = $this->options->includeRequestId ? ['requestId' => $requestId] : [];
        $request = $request->withAttribute(self::REQUEST_ID, $requestId)
            ->withAttribute(self::LOG_CONTEXT, $context);

        $response = $handler->handle($request);

        if ($this->options->requestEnabled) {
            $context['statusCode'] = $response->getStatusCode();
            if ($this->options->includeDuration) {
                $context['durationMs'] = (hrtime(true) - $startedAt) / 1_000_000;
            }
            $this->logger->info('HTTP request completed', $context);
        }

        return $response->withHeader('X-Request-ID', $requestId);
    }
}
