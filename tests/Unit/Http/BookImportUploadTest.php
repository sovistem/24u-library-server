<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Http;

use Library\Bootstrap\ApplicationFactory;
use Library\Configuration\Options\ImportOptions;
use Library\Http\BookImportUpload;
use Library\Tests\Support\TestConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/** Test the upload adapter and central Problem Details handler without publishing an import endpoint. */
final class BookImportUploadTest extends TestCase
{
    private const string EMPTY_BATCH = '{"schemaVersion":1,"books":[]}';
    private App $app;
    private ServerRequestInterface $request;

    /** Only this in-memory Slim application exposes the validation probe. */
    protected function setUp(): void
    {
        $config = TestConfiguration::create(import: new ImportOptions(64, 2));
        $this->app = ApplicationFactory::fromConfiguration($config);
        $upload = $this->app->getContainer()->get(BookImportUpload::class);
        $this->app->post('/probe', function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($upload): ResponseInterface {
            $upload->validate($request);
            return $response->withStatus(204);
        });
        $this->request = (new ServerRequestFactory())->createServerRequest('POST', '/probe')
            ->withHeader('Content-Type', 'multipart/form-data; boundary=example');
    }

    /** Deliberately use an unrelated name and MIME type, since the content decides validity. */
    private function file(string $body = self::EMPTY_BATCH, ?int $size = null, int $error = UPLOAD_ERR_OK): UploadedFile
    {
        return new UploadedFile((new StreamFactory())->createStream($body), 'untrusted.bin', 'text/plain', $size, $error);
    }

    /** Assert the public error contract without exposing file names or input in the response. */
    private function problem(ServerRequestInterface $request, int $status, string $code): array
    {
        $response = $this->app->handle($request);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $body = (string) $response->getBody();
        self::assertStringNotContainsString('untrusted.bin', $body);
        self::assertStringNotContainsString('private text', $body);
        $problem = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($code, $problem['code']);
        self::assertSame($response->getHeaderLine('X-Request-ID'), $problem['requestId']);

        return $problem;
    }

    /** Count bytes across multiple reads and process the published examples at the exact 5 MiB limit. */
    public function testFullSizeExample(): void
    {
        $app = ApplicationFactory::fromConfiguration(TestConfiguration::create());
        $upload = $app->getContainer()->get(BookImportUpload::class);
        $json = file_get_contents(__DIR__ . '/../../../examples/books.json');
        $file = $this->file(str_pad($json, 5242880));
        $result = $upload->validate($this->request->withUploadedFiles(['file' => $file]));
        self::assertSame([], $result->errors);
        self::assertCount(count(json_decode($json, flags: JSON_THROW_ON_ERROR)->books), $result->books);
        self::assertSame('Duna', $result->books[0]->title);
    }

    /** Only one uploaded file under the exact form field is supported. */
    public function testFormShape(): void
    {
        $file = $this->file();
        $this->problem($this->request->withHeader('Content-Type', 'application/json'), 415, 'UNSUPPORTED_MEDIA_TYPE');
        foreach ([[], ['books' => $file], ['file' => [$file]], ['file' => $file, 'extra' => $file]] as $files) {
            $problem = $this->problem($this->request->withUploadedFiles($files), 422, 'VALIDATION_FAILED');
            self::assertArrayHasKey('file', $problem['errors']);
        }
    }

    /** Read no more than one byte past the limit even when the advertised size is wrong. */
    public function testActualSize(): void
    {
        $valid = str_pad(self::EMPTY_BATCH, 64);
        $file = $this->file($valid);
        $file->getStream()->seek(10);
        self::assertSame(204, $this->app->handle($this->request->withUploadedFiles(['file' => $file]))->getStatusCode());
        foreach ([null, 1, 65] as $size) {
            $file = $this->file($valid . str_repeat(' ', 100), $size);
            $this->problem($this->request->withUploadedFiles(['file' => $file]), 413, 'PAYLOAD_TOO_LARGE');
            self::assertSame($size === 65 ? 0 : 65, $file->getStream()->tell());
        }
    }

    /** Distinguish broken JSON including invalid UTF-8 from a decoded but invalid envelope. */
    public function testMalformedFile(): void
    {
        foreach (['', '{"private text":', "\"\xff\""] as $body) {
            $this->problem($this->request->withUploadedFiles(['file' => $this->file($body)]), 400, 'INVALID_JSON');
        }
        $file = $this->file('{"schemaVersion":1,"books":[1,2,3]}');
        $problem = $this->problem($this->request->withUploadedFiles(['file' => $file]), 422, 'VALIDATION_FAILED');
        self::assertSame(['books' => ['TOO_MANY_ITEMS']], $problem['errors']);
    }

    /** Never parse a failed upload even if its readable prefix looks like a complete document. */
    public function testUploadFailures(): void
    {
        foreach ([UPLOAD_ERR_FORM_SIZE, UPLOAD_ERR_INI_SIZE] as $error) {
            $file = $this->file(error: $error);
            $this->problem($this->request->withUploadedFiles(['file' => $file]), 413, 'PAYLOAD_TOO_LARGE');
        }
        foreach ([UPLOAD_ERR_NO_FILE => 'REQUIRED', UPLOAD_ERR_PARTIAL => 'INCOMPLETE_UPLOAD'] as $error => $reason) {
            $file = $this->file(error: $error);
            $problem = $this->problem($this->request->withUploadedFiles(['file' => $file]), 422, 'VALIDATION_FAILED');
            self::assertSame(['file' => [$reason]], $problem['errors']);
        }
        $file = $this->file(error: UPLOAD_ERR_CANT_WRITE);
        $this->problem($this->request->withUploadedFiles(['file' => $file]), 500, 'INTERNAL_SERVER_ERROR');
    }
}
