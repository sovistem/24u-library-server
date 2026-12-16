<?php
declare(strict_types=1);

namespace Library\Configuration\Options;

use Library\Configuration\ConfigurationException;

/** Logging policy shared by HTTP and CLI entry points. */
final readonly class LoggingOptions
{
    //Maybe to enum named LogSeverity
    private const array LEVELS = [
        'debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency',
    ];

    public ?string $filePath;

    /** @throws ConfigurationException If a setting is unsupported or file rotation is unsafe. */
    public function __construct(
        public string $channel,
        public string $level,
        public string $output,
        public string $format,
        string $projectRoot,
        ?string $filePath = null,
        public ?int $maxFiles = null,
        public bool $requestEnabled = true,
        public bool $includeDuration = true,
        public bool $includeRequestId = true
    ) {
        if (trim($channel) === '' || strpbrk($channel, "\r\n") !== false) {
            throw new ConfigurationException('logging.channel must be a non-empty single line.');
        }

        if (!in_array($level, self::LEVELS, true)) {
            throw new ConfigurationException('logging.level must be a lowercase PSR-3 level.');
        }

        if (!in_array($output, ['stderr', 'file'], true)) {
            throw new ConfigurationException('logging.output must be stderr or file.');
        }

        if (!in_array($format, ['json', 'text'], true)) {
            throw new ConfigurationException('logging.format must be json or text.');
        }

        if ($output === 'stderr') {
            $this->filePath = null;
            return;
        }

        // Keep rotated files outside public/ and prevent glob patterns in file names.
        if ($filePath === null || !preg_match('~^var/log/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*\.log$~D', $filePath)) {
            throw new ConfigurationException('logging.file.path must name a .log file in var/log/.');
        }

        if ($maxFiles === null || $maxFiles < 1) {
            throw new ConfigurationException('logging.file.maxFiles must be positive.');
        }

        $this->filePath = $projectRoot . '/' . $filePath;
    }
}
