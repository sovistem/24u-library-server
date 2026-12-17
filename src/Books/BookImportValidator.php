<?php
declare(strict_types=1);

namespace Library\Books;

use Library\Configuration\Options\ImportOptions;
use Library\Http\ValidationException;
use stdClass;

final readonly class BookImportValidator
{
    public function __construct(private ImportOptions $options, private BookWriteValidator $validator)
    {
    }

    /** Reject the entire envelope before validating individual books in file order. */
    public function validate(mixed $document): ValidatedBookImport
    {
        if (!$document instanceof stdClass) {
            throw new ValidationException(['file' => ['INVALID_TYPE']]);
        }

        $envelopeErrors = [];
        if (array_diff(array_keys((array) $document), ['schemaVersion', 'books'])) {
            $envelopeErrors['file'] = ['UNKNOWN_FIELD'];
        }
        if (!isset($document->schemaVersion)) {
            $envelopeErrors['schemaVersion'] = ['REQUIRED'];
        } elseif (!is_int($document->schemaVersion)) {
            $envelopeErrors['schemaVersion'] = ['INVALID_TYPE'];
        } elseif ($document->schemaVersion !== 1) {
            $envelopeErrors['schemaVersion'] = ['UNSUPPORTED_VERSION'];
        }
        if (!isset($document->books)) {
            $envelopeErrors['books'] = ['REQUIRED'];
        } elseif (!is_array($document->books)) {
            $envelopeErrors['books'] = ['INVALID_TYPE'];
        } elseif (count($document->books) > $this->options->maxItems) {
            $envelopeErrors['books'] = ['TOO_MANY_ITEMS'];
        }
        if ($envelopeErrors !== []) {
            throw new ValidationException($envelopeErrors);
        }

        $books = [];
        $errors = [];
        foreach ($document->books as $index => $item) {
            try {
                $books[$index] = $this->validator->validate($item);
            } catch (ValidationException $error) {
                $errors[] = ['index' => $index, 'code' => 'VALIDATION_FAILED', 'errors' => $error->errors];
            }
        }

        return new ValidatedBookImport($books, $errors);
    }
}
