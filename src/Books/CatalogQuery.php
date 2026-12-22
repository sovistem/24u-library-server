<?php
declare(strict_types=1);

namespace Library\Books;

use Library\Http\ValidationException;

final readonly class CatalogQuery
{
    private const int MAX_PAGE_SIZE = 100;

    private function __construct(
        public int $page,
        public int $pageSize,
        public string $search,
        public CatalogSort $sortBy,
        public SortDirection $sortDirection
    ) {
    }

    public static function fromArray(array $input): self
    {
        $errors = [];
        $page = self::positiveInteger($input['page'] ?? '1');
        $size = self::positiveInteger($input['pageSize'] ?? '10');
        $sizeValid = $size !== null && $size <= self::MAX_PAGE_SIZE;
        if (!$sizeValid) {
            $errors['pageSize'] = ['OUT_OF_RANGE'];
        }
        // The SQL OFFSET is (page - 1) * pageSize; reject pages where it would overflow an integer.
        $offsetOverflows = $sizeValid && $page !== null && $page - 1 > intdiv(PHP_INT_MAX, $size);
        if ($page === null || $offsetOverflows) {
            $errors['page'] = ['OUT_OF_RANGE'];
        }

        $search = $input['search'] ?? '';
        if (!is_string($search) || !preg_match('/^.{0,255}$/usD', trim($search))) {
            $errors['search'] = ['INVALID_SEARCH'];
        }
        $sort = self::choice(CatalogSort::class, $input['sortBy'] ?? CatalogSort::Title->value);
        $direction = self::choice(SortDirection::class, $input['sortDirection'] ?? SortDirection::Asc->value);
        if ($sort === null) {
            $errors['sortBy'] = ['INVALID_CHOICE'];
        }
        if ($direction === null) {
            $errors['sortDirection'] = ['INVALID_CHOICE'];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return new self($page, $size, trim($search), $sort, $direction);
    }

    /**
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @return T|null
     */
    private static function choice(string $enum, mixed $value): ?\BackedEnum
    {
        return is_string($value) ? $enum::tryFrom($value) : null;
    }

    /** Parse a decimal string of digits as an integer >= 1; null when invalid or too large. */
    private static function positiveInteger(mixed $value): ?int
    {
        if (!is_string($value) || !ctype_digit($value)) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT);

        return $number === false || $number < 1 ? null : $number;
    }
}
