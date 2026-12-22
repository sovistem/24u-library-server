<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Books;

use Library\Books\CatalogQuery;
use Library\Http\ValidationException;
use PHPUnit\Framework\TestCase;

/** Verify query boundaries before building SQL. */
final class CatalogQueryTest extends TestCase
{
    /** Count Unicode characters independently of their UTF-8 byte length. */
    public function testDefaultsAndSearchLength(): void
    {
        $word = str_repeat('ř', 255);
        $query = CatalogQuery::fromArray(['search' => " $word "]);
        self::assertSame($word, $query->search);
        self::assertSame([1, 10, 'title', 'asc'], [$query->page, $query->pageSize, $query->sortBy->value, $query->sortDirection->value]);
    }

    /** Reject overflow even if the page number alone fits a native integer. */
    public function testInvalidParameters(): void
    {
        foreach ([
            ['page' => (string) PHP_INT_MAX],
            ['page' => '0', 'pageSize' => '101'],
            ['pageSize' => '1.2', 'search' => str_repeat('ř', 256)],
            ['sortBy' => 'rating', 'sortDirection' => 'desc, title', 'search' => []],
        ] as $input) {
            try {
                CatalogQuery::fromArray($input);
                self::fail('Expected validation errors.');
            } catch (ValidationException $error) {
                self::assertEqualsCanonicalizing(array_keys($input), array_keys($error->errors));
            }
        }
    }
}
