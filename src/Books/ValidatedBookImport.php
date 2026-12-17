<?php
declare(strict_types=1);

namespace Library\Books;

/** Valid candidates retain their source indices. Only the database can determine duplicates. */
final readonly class ValidatedBookImport
{
    /**
     * @param array<int, BookWrite> $books
     * @param list<array{index: int, code: string, errors: array<string, list<string>>}> $errors
     */
    public function __construct(public array $books, public array $errors)
    {
    }

    public function totalItems(): int
    {
        return count($this->books) + count($this->errors);
    }
}
