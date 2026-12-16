<?php
declare(strict_types=1);

namespace Library\Logging;

use DateTimeZone;
use Library\Configuration\Options\LoggingOptions;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;

/** Configure one UTC logger per application container. */
final class LoggerFactory
{
    /** Select a destination and formatter independently of the environment name. */
    public static function create(LoggingOptions $options): LoggerInterface
    {
        $utc = new DateTimeZone('UTC');
        $handler = $options->output === 'file'
            ? new RotatingFileHandler(
                filename: $options->filePath,
                maxFiles: $options->maxFiles,
                level: $options->level,
                filePermission: 0600,
                useLocking: true,
                timezone: $utc
            )
            : new StreamHandler('php://stderr', $options->level);

        $handler->setFormatter($options->format === 'json'
            ? new JsonFormatter()
            : new LineFormatter(ignoreEmptyContextAndExtra: true));

        $logger = new Logger($options->channel, [$handler], timezone: $utc);
        $logger->setExceptionHandler(static function (): void {
            // A failed write must not expose the original record or interrupt error handling.
            error_log('Application log write failed.');
        });

        return $logger;
    }
}
