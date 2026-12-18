<?php
declare(strict_types=1);

namespace Library\Books;

use RuntimeException;

/** The export would not fit the import limits, so it could not be imported back (D-37). */
final class ExportLimitException extends RuntimeException
{
}
