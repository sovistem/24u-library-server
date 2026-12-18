<?php
declare(strict_types=1);

namespace Library\Tests\Integration;

use Library\Auth\SessionService;
use Library\Auth\TokenPair;
use Library\Bootstrap\ApplicationFactory;
use Library\Configuration\Options\ImportOptions;
use Library\Database\PdoFactory;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\TestConfiguration;
use Library\Users\AdminRepository;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Ramsey\Uuid\Uuid;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/**
 * Verify the protected export (D-37): attachment headers, catalog filter and order, import format,
 * refusal above import limits and a round trip through the real import endpoint.
 */
final class ExportBooksTest extends TestCase
{
    private PDO $observer;
    private string $userId;
    private TokenPair $pair;

    /** Each test owns its books through a unique author family name used as the search term. */
    protected function setUp(): void
    {
        $this->observer = PdoFactory::create(IntegrationDatabase::options());
        $this->userId = Uuid::uuid7()->toString();
    }

    /** Remove only this test's books and user (sessions cascade). */
    protected function tearDown(): void
    {
        $this->observer->prepare('DELETE FROM books WHERE author_family_name = ?')->execute([$this->userId]);
        $this->observer->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);
    }

    /** Build an application with the given limits and a committed access token for this test's user. */
    private function app(ImportOptions $limits = new ImportOptions(5242880, 1000)): App
    {
        $app = ApplicationFactory::fromConfiguration(
            TestConfiguration::create(database: IntegrationDatabase::options(), import: $limits)
        );
        if (!isset($this->pair)) {
            $app->getContainer()->get(AdminRepository::class)->insertUser($this->userId, 'export-test', 'Test', 'User');
            $this->pair = $app->getContainer()->get(SessionService::class)->start($this->userId);
        }

        return $app;
    }

    /** Insert books directly so the export is tested independently of the import code. */
    private function seed(): void
    {
        $insert = $this->observer->prepare(<<<'SQL'
            INSERT INTO books (id, title, author_given_names, author_family_name, publication_year,
                               annotation, rating, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
            SQL);
        foreach ([['Žlutý kůň', 'Ema', 1990, "Řádek 1\nŘádek 2 / \"citace\"", 5.0], ['Alfa', '', 2001, null, null]] as $b) {
            $insert->execute([Uuid::uuid7()->toString(), $b[0], $b[1], $this->userId, $b[2], $b[3], $b[4]]);
        }
    }

    /** Export only this test's books; the page parameters must be ignored. */
    private function export(App $app, string $query = '', ?string $token = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            '/api/books/export?page=2&pageSize=1&search=' . rawurlencode($this->userId) . $query
        );

        return $app->handle($request->withHeader('Authorization', 'Bearer ' . ($token ?? $this->pair->access())));
    }

    /** The file is an attachment in the import envelope, ordered like the catalog, without IDs or timestamps. */
    public function testExportsAttachmentInImportFormat(): void
    {
        $app = $this->app();
        $this->seed();
        $response = $this->export($app, '&sortBy=title&sortDirection=desc');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/octet-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame('attachment; filename="books.json"', $response->getHeaderLine('Content-Disposition'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame([
            'schemaVersion' => 1,
            'books' => [
                [
                    'title' => 'Žlutý kůň',
                    'author' => ['givenNames' => 'Ema', 'familyName' => $this->userId],
                    'publicationYear' => 1990,
                    'annotation' => "Řádek 1\nŘádek 2 / \"citace\"",
                    'rating' => 5.0,
                ],
                [
                    'title' => 'Alfa',
                    'author' => ['givenNames' => '', 'familyName' => $this->userId],
                    'publicationYear' => 2001,
                    'annotation' => null,
                    'rating' => null,
                ],
            ],
        ], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));
    }

    /** D-37 requires a round trip: importing the exported file reports only duplicates and changes nothing. */
    public function testExportedFileImportsBackAsDuplicates(): void
    {
        $app = $this->app();
        $this->seed();
        $json = (string) $this->export($app)->getBody();
        $file = new UploadedFile((new StreamFactory())->createStream($json), 'books.json', 'application/json', strlen($json));
        $import = (new ServerRequestFactory())->createServerRequest('POST', '/api/books/import')
            ->withHeader('Authorization', 'Bearer ' . $this->pair->access())
            ->withHeader('Content-Type', 'multipart/form-data; boundary=test')
            ->withUploadedFiles(['file' => $file]);
        $response = $app->handle($import);

        self::assertSame(200, $response->getStatusCode());
        $result = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['totalItems' => 2, 'importedItems' => 0, 'duplicateItems' => 2, 'invalidItems' => 0, 'errors' => []], $result);
        $count = $this->observer->prepare('SELECT COUNT(*) FROM books WHERE author_family_name = ?');
        $count->execute([$this->userId]);
        self::assertSame(2, (int) $count->fetchColumn());
    }

    /** Too many books or too many bytes for a re-import is refused as a whole, never truncated. */
    public function testRefusesExportAboveImportLimits(): void
    {
        foreach ([new ImportOptions(5242880, 1), new ImportOptions(100, 1000)] as $limits) {
            $app = $this->app($limits);
            if ($limits->maxItems === 1) {
                $this->seed();
            }
            $response = $this->export($app);

            self::assertSame(422, $response->getStatusCode());
            self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
            self::assertSame('', $response->getHeaderLine('Content-Disposition'));
            self::assertSame('EXPORT_LIMIT_EXCEEDED', json_decode((string) $response->getBody(), true)['code']);
        }
    }

    /** Only an authenticated administrator may export; a missing or revoked token gets 401 without a file. */
    public function testRequiresBearerToken(): void
    {
        $app = $this->app();
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/books/export');
        self::assertSame(401, $app->handle($request)->getStatusCode());
        self::assertSame(401, $this->export($app, token: 'invalid')->getStatusCode());
    }

    /** Invalid sorting is rejected with the same validation as the catalog. */
    public function testValidatesCatalogParameters(): void
    {
        $response = $this->export($this->app(), '&sortBy=id');
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('VALIDATION_FAILED', json_decode((string) $response->getBody(), true)['code']);
    }
}
