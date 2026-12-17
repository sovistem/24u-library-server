<?php
declare(strict_types=1);

namespace Library\Http;

use JsonException;
use Library\Books\BookImportValidator;
use Library\Books\ValidatedBookImport;
use Library\Configuration\Options\ImportOptions;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpException;

final readonly class BookImportUpload
{
    public function __construct(private ImportOptions $options, private BookImportValidator $validator)
    {
    }

    public function validate(ServerRequestInterface $request): ValidatedBookImport
    {
        $type = explode(';', $request->getHeaderLine('Content-Type'), 2)[0];
        if (strtolower(trim($type)) !== 'multipart/form-data') {
            throw new HttpException($request, code: 415);
        }

        $files = $request->getUploadedFiles();
        $file = $files['file'] ?? null;
        if ($file === null) {
            throw new ValidationException(['file' => ['REQUIRED']]);
        }
        if (count($files) !== 1 || !$file instanceof UploadedFileInterface) {
            throw new ValidationException(['file' => ['SINGLE_FILE_REQUIRED']]);
        }

        $json = $this->readFile($request, $file);
        try {
            $document = json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpBadRequestException($request);
        }

        return $this->validator->validate($document);
    }

    private function readFile(ServerRequestInterface $request, UploadedFileInterface $file): string
    {
        switch ($file->getError()) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                throw new HttpException($request, code: 413);
            case UPLOAD_ERR_NO_FILE:
                throw new ValidationException(['file' => ['REQUIRED']]);
            case UPLOAD_ERR_PARTIAL:
                throw new ValidationException(['file' => ['INCOMPLETE_UPLOAD']]);
            default:
                throw new RuntimeException('File upload failed.');
        }

        $limit = $this->options->maxFileSizeBytes;
        if ($file->getSize() > $limit) {
            throw new HttpException($request, code: 413);
        }

        // Read at most one extra byte, even if the reported size is missing or inaccurate.
        $stream = $file->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $json = '';
        while (!$stream->eof()) {
            $chunk = $stream->read(min(8192, $limit + 1 - strlen($json)));
            if ($chunk === '' && !$stream->eof()) {
                throw new RuntimeException('Cannot read uploaded file.');
            }
            $json .= $chunk;
            if (strlen($json) > $limit) {
                throw new HttpException($request, code: 413);
            }
        }

        return $json;
    }
}
