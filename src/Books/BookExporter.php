<?php
declare(strict_types=1);

namespace Library\Books;

use Library\Configuration\Options\ImportOptions;

/** Build an export file in the import format. Refuse instead of truncating when import limits are exceeded. */
final readonly class BookExporter
{
    public const int SCHEMA_VERSION = 1;

    public function __construct(private CatalogRepository $catalog, private ImportOptions $limits)
    {
    }

    /**
     * @return string UTF-8 JSON with the import envelope {"schemaVersion":1,"books":[...]}.
     * @throws ExportLimitException If the result has more books or bytes than an import accepts.
     */
    public function export(CatalogQuery $query): string
    {
        // Count first so an oversized catalog is rejected without loading it.
        if ($this->catalog->count($query->search) > $this->limits->maxItems) {
            throw new ExportLimitException();
        }

        $json = json_encode(
            ['schemaVersion' => self::SCHEMA_VERSION, 'books' => $this->catalog->forExport($query)],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_PRESERVE_ZERO_FRACTION
        );
        if (strlen($json) > $this->limits->maxFileSizeBytes) {
            throw new ExportLimitException();
        }

        return $json;
    }
}
