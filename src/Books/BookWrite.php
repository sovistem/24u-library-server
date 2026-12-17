<?php
declare(strict_types=1);

namespace Library\Books;

/** Editable fields shared by create, full replacement and individual import items. */
final readonly class BookWrite
{
    public function __construct(
        public string $title,
        public string $authorGivenNames,
        public string $authorFamilyName,
        public int $publicationYear,
        public ?string $annotation,
        public ?float $rating
    ) {
    }

    /** Compare normalized values exactly, including case-only edits and numeric-looking titles. */
    public function matches(array $detail): bool
    {
        return $this->title === $detail['title']
            && $this->authorGivenNames === $detail['author']['givenNames']
            && $this->authorFamilyName === $detail['author']['familyName']
            && $this->publicationYear === $detail['publicationYear']
            && $this->annotation === $detail['annotation']
            && $this->rating === $detail['rating'];
    }
}
