<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Books;

use Library\Books\BookImportValidator;
use Library\Books\BookWriteValidator;
use Library\Configuration\Options\ImportOptions;
use Library\Http\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Keep file-level failures distinct from recoverable book errors. */
final class BookImportValidatorTest extends TestCase
{
    /** Use the approved item limit unless a test exercises a lower configured value. */
    private function validator(int $limit = 1000): BookImportValidator
    {
        return new BookImportValidator(new ImportOptions(5242880, $limit), new BookWriteValidator());
    }

    /** Reject invalid envelopes even when the books array would otherwise be empty. */
    #[DataProvider('invalidEnvelopes')]
    public function testInvalidEnvelope(string $json, array $expected): void
    {
        try {
            $this->validator()->validate(json_decode($json, flags: JSON_THROW_ON_ERROR));
            self::fail('Expected file-level validation errors.');
        } catch (ValidationException $exception) {
            self::assertSame($expected, $exception->errors);
        }
    }

    /** Object decoding must preserve the difference between an empty object and a JSON array. */
    public static function invalidEnvelopes(): iterable
    {
        yield 'null' => ['null', ['file' => ['INVALID_TYPE']]];
        yield 'array' => ['[]', ['file' => ['INVALID_TYPE']]];
        yield 'missing fields' => ['{}', ['schemaVersion' => ['REQUIRED'], 'books' => ['REQUIRED']]];
        yield 'unknown field' => ['{"schemaVersion":1,"books":[],"id":null}', ['file' => ['UNKNOWN_FIELD']]];
        yield 'unsupported' => ['{"schemaVersion":2,"books":[]}', ['schemaVersion' => ['UNSUPPORTED_VERSION']]];
        foreach (['true', '"1"', '1.0'] as $version) {
            yield "version $version" => ['{"schemaVersion":' . $version . ',"books":[]}', ['schemaVersion' => ['INVALID_TYPE']]];
        }
        yield 'object' => ['{"schemaVersion":1,"books":{}}', ['books' => ['INVALID_TYPE']]];
    }

    /** Empty imports succeed and all items count toward the limit, including invalid ones. */
    public function testItemLimits(): void
    {
        foreach ([1, 1000] as $limit) {
            $validator = $this->validator($limit);
            $input = (object) ['schemaVersion' => 1, 'books' => []];
            self::assertSame(0, $validator->validate($input)->totalItems());
            $input->books = array_fill(0, $limit, null);
            $result = $validator->validate($input);
            self::assertSame([], $result->books);
            self::assertCount($limit, $result->errors);
            self::assertSame($limit, $result->totalItems());
            $input->books[] = null;
            try {
                $validator->validate($input);
                self::fail('Too many items must reject the entire document.');
            } catch (ValidationException $exception) {
                self::assertSame(['books' => ['TOO_MANY_ITEMS']], $exception->errors);
            }
        }
    }

    /** Preserve original positions and duplicate candidates for the later transaction. */
    public function testMixedBatch(): void
    {
        $book = (object) ['title' => '  Bílá   nemoc ', 'author' => (object) ['familyName' => ' Čapek '],
            'publicationYear' => 1937];
        $invalid = clone $book;
        $invalid->title = ' ';
        $invalid->rating = 4.49;
        $result = $this->validator()->validate((object) [
            'schemaVersion' => 1,
            'books' => [$invalid, $book, 'private text', $book],
        ]);

        self::assertSame(4, $result->totalItems());
        self::assertSame([1, 3], array_keys($result->books));
        self::assertSame('Bílá nemoc', $result->books[1]->title);
        self::assertSame('Čapek', $result->books[3]->authorFamilyName);
        self::assertSame([
            ['index' => 0, 'code' => 'VALIDATION_FAILED', 'errors' => ['title' => ['REQUIRED'], 'rating' => ['INVALID_STEP']]],
            ['index' => 2, 'code' => 'VALIDATION_FAILED', 'errors' => ['book' => ['INVALID_TYPE']]],
        ], $result->errors);
    }
}
