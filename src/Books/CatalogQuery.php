<?php
declare(strict_types=1);

namespace Library\Books;

use Library\Http\ValidationException;

final readonly class CatalogQuery
{
    private function __construct(
        public int $page,
        public int $pageSize,
        public string $search,
        public string $sortBy,
        public string $sortDirection
    ) {
    }

    public static function fromArray(array $input): self
    {
        $errors = [];
        $page = self::positiveInteger($input['page'] ?? '1');
        $size = self::positiveInteger($input['pageSize'] ?? '10');
        if ($size < 1 || $size > 100) {
            $errors['pageSize'] = ['OUT_OF_RANGE'];
        }
        if ($page < 1 || ($size > 0 && $page - 1 > intdiv(PHP_INT_MAX, $size))) {
            $errors['page'] = ['OUT_OF_RANGE'];
        }

        $search = $input['search'] ?? '';
        if (!is_string($search) || !preg_match('/^.{0,255}$/usD', trim($search))) {
            $errors['search'] = ['INVALID_SEARCH'];
        }
        $sort = $input['sortBy'] ?? 'title';
        $direction = $input['sortDirection'] ?? 'asc';
        if (!in_array($sort, ['title', 'author', 'publicationYear'], true)) {
            $errors['sortBy'] = ['INVALID_CHOICE'];
        }
        if (!in_array($direction, ['asc', 'desc'], true)) {
            $errors['sortDirection'] = ['INVALID_CHOICE'];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return new self($page, $size, trim($search), $sort, $direction);
    }

    private static function positiveInteger(mixed $value): int
    {
        if (!is_string($value) || !ctype_digit($value)) {
            return 0;
        }

        return filter_var($value, FILTER_VALIDATE_INT) ?: 0;
    }
}
