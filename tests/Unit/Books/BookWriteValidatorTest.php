<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Books;

use Library\Books\BookWriteValidator;
use Library\Http\ValidationException;
use PHPUnit\Framework\TestCase;
use stdClass;

/** Keep manual writes and decoded import items on the same book contract. */
final class BookWriteValidatorTest extends TestCase
{
    /** A minimal valid book makes each invalid field independent of the others. */
    private function book(): stdClass
    {
        return (object) ['title' => 'Duna', 'author' => (object) ['familyName' => 'Herbert'], 'publicationYear' => 1965];
    }

    /** Compare all field errors so an invalid parent cannot produce misleading child errors. */
    private function assertErrors(mixed $input, array $expected): void
    {
        try {
            (new BookWriteValidator())->validate($input);
            self::fail('Expected validation errors.');
        } catch (ValidationException $error) {
            self::assertEquals($expected, $error->errors);
        }
    }

    /** Decode the published examples exactly as the future import endpoint will. */
    public function testExampleItems(): void
    {
        $json = file_get_contents(__DIR__ . '/../../../examples/books.json');
        $items = json_decode($json, flags: JSON_THROW_ON_ERROR)->books;
        self::assertNotEmpty($items);
        $validator = new BookWriteValidator();
        foreach ($items as $item) {
            $book = $validator->validate($item);
            self::assertSame($item->title, $book->title);
            self::assertSame($item->publicationYear, $book->publicationYear);
            self::assertSame($item->author->familyName, $book->authorFamilyName);
        }
    }

    /** Preserve paragraphs and literal text while normalizing only the three identity strings. */
    public function testWhitespaceAndPlainText(): void
    {
        $input = $this->book();
        $input->title = "  Žluťoučký\u{00a0}  kůň\t";
        $input->author->givenNames = " J.\t R.  R. ";
        $input->author->familyName = "\nČapek  Novák ";
        $input->annotation = "  <b>Text</b> & další\n\nOdstavec  ";
        $book = (new BookWriteValidator())->validate($input);
        self::assertSame('Žluťoučký kůň', $book->title);
        self::assertSame('J. R. R.', $book->authorGivenNames);
        self::assertSame('Čapek Novák', $book->authorFamilyName);
        self::assertSame($input->annotation, $book->annotation);
    }

    /** PUT must clear omitted values just like explicit null, without treating the title "0" as empty. */
    public function testOptionalDefaults(): void
    {
        $input = $this->book();
        $input->title = '0';
        $validator = new BookWriteValidator();
        $book = $validator->validate($input);
        self::assertSame('0', $book->title);
        self::assertSame('', $book->authorGivenNames);
        self::assertNull($book->annotation);
        self::assertNull($book->rating);
        $input->author->givenNames = $input->annotation = $input->rating = null;
        self::assertEquals($book, $validator->validate($input));
        $input->author->givenNames = "\t\u{00a0}";
        self::assertEquals($book, $validator->validate($input));
    }

    /** Enforce the schema limits in Unicode characters before collapsing whitespace. */
    public function testUnicodeLengths(): void
    {
        $input = $this->book();
        $input->title = $input->author->givenNames = $input->author->familyName = str_repeat('ř', 255);
        $input->annotation = str_repeat('📖', 10000);
        $book = (new BookWriteValidator())->validate($input);
        self::assertSame($input->title, $book->title);
        self::assertSame($input->annotation, $book->annotation);
        $input->title .= ' ';
        $input->author->givenNames .= 'a';
        $input->author->familyName .= 'č';
        $input->annotation .= 'x';
        $this->assertErrors($input, array_fill_keys(
            ['title', 'author.givenNames', 'author.familyName', 'annotation'], ['TOO_LONG']
        ));
    }

    /** Reject arrays, missing required values and whitespace-only names in a single pass. */
    public function testRequiredFields(): void
    {
        foreach ([null, [], 1, 'book'] as $value) {
            $this->assertErrors($value, ['book' => ['INVALID_TYPE']]);
        }
        $this->assertErrors(new stdClass(), [
            'title' => ['REQUIRED'], 'author' => ['REQUIRED'], 'publicationYear' => ['REQUIRED'],
        ]);
        $input = $this->book();
        $input->author = [];
        $this->assertErrors($input, ['author' => ['INVALID_TYPE']]);
        $input->author = new stdClass();
        $this->assertErrors($input, ['author.familyName' => ['REQUIRED']]);
        $input->title = "\t\u{2003}";
        $input->author->familyName = " \n";
        $this->assertErrors($input, ['title' => ['REQUIRED'], 'author.familyName' => ['REQUIRED']]);
    }

    /** Neither nested objects nor JSON scalars should be coerced into text. */
    public function testTextTypes(): void
    {
        $input = $this->book();
        $input->title = 1984;
        $input->author->familyName = false;
        $input->author->givenNames = [];
        $input->annotation = new stdClass();
        $this->assertErrors($input, array_fill_keys(
            ['title', 'author.givenNames', 'author.familyName', 'annotation'], ['INVALID_TYPE']
        ));
    }

    /** Reject server-owned and unknown properties even when their values are null. */
    public function testUnexpectedFields(): void
    {
        foreach (['id', 'createdAt', 'updatedAt', 'extra'] as $name) {
            $input = $this->book();
            $input->$name = null;
            $input->author->id = 123;
            $this->assertErrors($input, ['book' => ['UNKNOWN_FIELD'], 'author' => ['UNKNOWN_FIELD']]);
        }
    }

    /** The upper bound follows the UTC calendar without a yearly configuration change. */
    public function testYear(): void
    {
        $input = $this->book();
        $current = (int) gmdate('Y');
        foreach ([1, $current] as $year) {
            $input->publicationYear = $year;
            self::assertSame($year, (new BookWriteValidator())->validate($input)->publicationYear);
        }
        foreach ([0, -1, $current + 1] as $year) {
            $input->publicationYear = $year;
            $this->assertErrors($input, ['publicationYear' => ['OUT_OF_RANGE']]);
        }
        foreach ([true, '1965', 1965.0, 1965.5] as $year) {
            $input->publicationYear = $year;
            $this->assertErrors($input, ['publicationYear' => ['INVALID_TYPE']]);
        }
    }

    /** Reject off-step values before DECIMAL conversion could round them to a valid half star. */
    public function testRating(): void
    {
        $input = $this->book();
        foreach (range(1, 10) as $halfStars) {
            $input->rating = $halfStars / 2;
            self::assertSame($halfStars / 2.0, (new BookWriteValidator())->validate($input)->rating);
        }
        foreach (['INVALID_TYPE' => [true, '4.5', []], 'OUT_OF_RANGE' => [0, 0.49, 5.1, INF],
            'INVALID_STEP' => [1.25, 4.49, 4.500001]] as $code => $ratings) {
            foreach ($ratings as $rating) {
                $input->rating = $rating;
                $this->assertErrors($input, ['rating' => [$code]]);
            }
        }
    }
}
