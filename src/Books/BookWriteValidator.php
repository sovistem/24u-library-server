<?php
declare(strict_types=1);

namespace Library\Books;

use Library\Http\ValidationException;
use Respect\Validation\ValidatorBuilder as V;
use stdClass;

/**
 * Respect/Validation handles type and length checks (D-21). Plain PHP covers what it cannot express
 * directly: the 0.5 rating step, finite numbers and JSON object vs. array.
 */
final class BookWriteValidator
{
    /** Validate one decoded JSON value, keeping objects distinct from arrays. */
    public function validate(mixed $book): BookWrite
    {
        if (!$book instanceof stdClass) {
            throw new ValidationException(['book' => ['INVALID_TYPE']]);
        }

        $errors = [];
        $fields = ['title', 'author', 'publicationYear', 'annotation', 'rating'];
        if (array_diff(array_keys((array) $book), $fields)) {
            $errors['book'] = ['UNKNOWN_FIELD'];
        }

        // Stay defined even when author is invalid; validation errors are thrown before they are used.
        $givenNames = '';
        $familyName = '';
        $title = $this->identityText($book->title ?? null, 'title', $errors);
        $author = $book->author ?? null;
        if (!$author instanceof stdClass) {
            $errors['author'] = [$author === null ? 'REQUIRED' : 'INVALID_TYPE'];
        } else {
            if (array_diff(array_keys((array) $author), ['givenNames', 'familyName'])) {
                $errors['author'] = ['UNKNOWN_FIELD'];
            }
            $givenNames = $this->identityText($author->givenNames ?? '', 'author.givenNames', $errors, false);
            $familyName = $this->identityText($author->familyName ?? null, 'author.familyName', $errors);
        }

        $year = $book->publicationYear ?? null;
        if ($year === null) {
            $errors['publicationYear'] = ['REQUIRED'];
        } elseif (!V::intType()->isValid($year)) {
            $errors['publicationYear'] = ['INVALID_TYPE'];
        } elseif (!V::between(1, (int) gmdate('Y'))->isValid($year)) {
            $errors['publicationYear'] = ['OUT_OF_RANGE'];
        }

        $annotation = $book->annotation ?? null;
        if ($annotation !== null) {
            if (!V::stringType()->isValid($annotation)) {
                $errors['annotation'] = ['INVALID_TYPE'];
            } elseif (!V::lengthLessThanOrEqual(10000)->isValid($annotation)) {
                $errors['annotation'] = ['TOO_LONG'];
            }
        }

        $rating = $book->rating ?? null;
        if ($rating !== null) {
            if (!is_int($rating) && !is_float($rating)) {
                $errors['rating'] = ['INVALID_TYPE'];
            } elseif (!is_finite($rating) || $rating < 0.5 || $rating > 5) {
                $errors['rating'] = ['OUT_OF_RANGE'];
            } elseif (fmod($rating, 0.5) !== 0.0) {
                $errors['rating'] = ['INVALID_STEP'];
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return new BookWrite($title, $givenNames, $familyName, $year, $annotation, $rating);
    }

    /** @param array<string, list<string>> $errors */
    private function identityText(mixed $value, string $field, array &$errors, bool $required = true): string
    {
        if ($value === null) {
            $errors[$field] = ['REQUIRED'];
        } elseif (!V::stringType()->isValid($value)) {
            $errors[$field] = ['INVALID_TYPE'];
        } elseif (!V::lengthLessThanOrEqual(255)->isValid($value)) {
            $errors[$field] = ['TOO_LONG'];
        } else {
            // JSON decoding guarantees UTF-8. Preserve case and accents for the database collation.
            $normalized = trim(preg_replace('/\s+/u', ' ', $value), ' ');
            if (!$required || $normalized !== '') {
                return $normalized;
            }
            $errors[$field] = ['REQUIRED'];
        }

        return '';
    }
}
