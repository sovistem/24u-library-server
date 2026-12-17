<?php
declare(strict_types=1);

namespace Library\Configuration\Options;

use Library\Configuration\ConfigurationException;

/** Deployments can lower the import limits within the agreed file contract. */
final readonly class ImportOptions
{
    public const int MAX_FILE_SIZE_BYTES = 5 * 1024 * 1024;
    public const int MAX_ITEMS = 1000;

    public function __construct(public int $maxFileSizeBytes, public int $maxItems)
    {
        if ($maxFileSizeBytes < 1 || $maxFileSizeBytes > self::MAX_FILE_SIZE_BYTES) {
            throw new ConfigurationException('import.maxFileSizeBytes must be between 1 and 5242880.');
        }
        if ($maxItems < 1 || $maxItems > self::MAX_ITEMS) {
            throw new ConfigurationException('import.maxItems must be between 1 and 1000.');
        }
    }
}
