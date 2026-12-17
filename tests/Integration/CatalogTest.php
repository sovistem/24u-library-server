<?php
declare(strict_types=1);

namespace Library\Tests\Integration;

use Library\Bootstrap\ApplicationFactory;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\TestConfiguration;
use PDO;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Exercise the public Slim route against the migrated MariaDB schema. */
final class CatalogTest extends TestCase
{
    private App $app;
    private PDO $db;

    /** Keep fixtures visible to the controller on its own connection. */
    protected function setUp(): void
    {
        $this->app = ApplicationFactory::fromConfiguration(TestConfiguration::create(database: IntegrationDatabase::options()));
        $this->db = $this->app->getContainer()->get(PDO::class);
        $this->db->beginTransaction();
    }

    /** Restore the empty catalog for other integration tests. */
    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    /** Dispatch a real query string through the request parser and error middleware. */
    private function get(array $parameters, int $status = 200, string $path = '/api/books'): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', $path . '?' . http_build_query($parameters));
        $response = $this->app->handle($request);
        self::assertSame($status, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** The public total includes distinct editions and tracks deletions even with catalog filters present. */
    public function testPublicStatistics(): void
    {
        $path = '/api/statistics';
        self::assertSame(['totalBooks' => 0], $this->get([], path: $path));
        $insert = $this->db->prepare(<<<'SQL'
            INSERT INTO books (id, title, author_given_names, author_family_name, publication_year, created_at, updated_at)
            VALUES (?, 'Duna', 'Frank', 'Herbert', ?, NOW(), NOW())
            SQL);
        $id = Uuid::uuid7()->toString();
        $insert->execute([$id, 1965]);
        $insert->execute([Uuid::uuid7()->toString(), 1966]);
        $params = ['search' => '1965', 'page' => 2, 'pageSize' => 1];
        self::assertSame(1, $this->get($params)['pagination']['totalItems']);
        self::assertSame(['totalBooks' => 2], $this->get($params, path: $path));
        $this->db->prepare('DELETE FROM books WHERE id = ?')->execute([$id]);
        self::assertSame(['totalBooks' => 1], $this->get([], path: $path));
    }

    /** Match words across fields, preserve literal wildcards and return typed list data. */
    public function testSearchAndPagination(): void
    {
        self::assertSame(0, $this->get([])['pagination']['totalPages']);
        $insert = $this->db->prepare(<<<'SQL'
            INSERT INTO books (id, title, author_given_names, author_family_name, publication_year,
                rating, created_at, updated_at) VALUES (?, ?, 'Karel', ?, ?, ?, NOW(), NOW())
            SQL);
        $id = Uuid::uuid7()->toString();
        $insert->execute([$id, 'Test!%_', 'Čapek', 1921, '4.5']);
        $insert->execute([Uuid::uuid7()->toString(), 'Test!ab', 'Čapek', 1922, null]);
        $insert->execute([Uuid::uuid7()->toString(), 'Test!ab', 'Novák', 1923, null]);

        $params = ['search' => 'CAPEK  kaRel 19 test', 'sortBy' => 'publicationYear', 'sortDirection' => 'desc', 'pageSize' => 1];
        $first = $this->get($params);
        self::assertSame(['page' => 1, 'pageSize' => 1, 'totalItems' => 2, 'totalPages' => 2], $first['pagination']);
        self::assertNull($first['items'][0]['rating']);
        $second = $this->get($params + ['page' => 2]);
        self::assertSame([[
            'id' => $id, 'title' => 'Test!%_', 'author' => ['givenNames' => 'Karel', 'familyName' => 'Čapek'],
            'publicationYear' => 1921, 'rating' => 4.5,
        ]], $second['items']);
        self::assertSame([], $this->get($params + ['page' => 3])['items']);
        self::assertSame($second['items'], $this->get(['search' => '!%_', 'sortBy' => 'author'])['items']);
    }

    /** Invalid sort expressions must produce a safe field error. */
    public function testInvalidSort(): void
    {
        $problem = $this->get(['sortBy' => 'title desc'], 422);
        self::assertSame('VALIDATION_FAILED', $problem['code']);
        self::assertSame(['sortBy' => ['INVALID_CHOICE']], $problem['errors']);
        self::assertTrue(Uuid::isValid($problem['requestId']));
    }

    /** Detail extends the list item and preserves nullable fields and UTC microseconds. */
    public function testBookDetail(): void
    {
        $insert = $this->db->prepare(<<<'SQL'
            INSERT INTO books (id, title, author_given_names, author_family_name, publication_year,
                annotation, rating, created_at, updated_at)
            VALUES (?, ?, 'Karel', 'Čapek', 1921, ?, ?, '2026-01-02 12:34:56.123456', '2026-12-01 09:00:00')
            SQL);
        foreach ([['R.U.R.', "První řádek\nDruhý řádek", 4.5], ['Test', null, null]] as [$title, $annotation, $rating]) {
            $id = Uuid::uuid7()->toString();
            $insert->execute([$id, $title, $annotation, $rating]);
            $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/books/' . $id);
            $response = $this->app->handle($request);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
            self::assertSame([
                'id' => $id,
                'title' => $title,
                'author' => ['givenNames' => 'Karel', 'familyName' => 'Čapek'],
                'publicationYear' => 1921,
                'rating' => $rating,
                'annotation' => $annotation,
                'createdAt' => '2026-01-02T12:34:56.123456Z',
                'updatedAt' => '2026-12-01T09:00:00.000000Z',
            ], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));
        }
    }

    /** Unknown and malformed identifiers share the public Problem Details contract. */
    public function testMissingBook(): void
    {
        foreach ([Uuid::uuid7()->toString(), 'invalid', Uuid::uuid4()->toString()] as $id) {
            $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/books/' . $id);
            $response = $this->app->handle($request);
            self::assertSame(404, $response->getStatusCode());
            self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
            $problem = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('NOT_FOUND', $problem['code']);
            self::assertSame($response->getHeaderLine('X-Request-ID'), $problem['requestId']);
        }
    }

    /** Printing must match all catalog pages, even beyond the maximum page size. */
    public function testPrintIncludesAllFilteredBooksInCatalogOrder(): void
    {
        $insert = $this->db->prepare(<<<'SQL'
            INSERT INTO books (id, title, author_family_name, publication_year, created_at, updated_at)
            VALUES (?, ?, ?, ?, NOW(), NOW())
            SQL);
        for ($i = 0; $i < 101; $i++) {
            $insert->execute([Uuid::uuid7()->toString(), "Kniha $i", 'Čapek', 1920 + ($i % 3)]);
        }
        $insert->execute([Uuid::uuid7()->toString(), 'Kniha', 'Novák', 1920]);

        $filter = ['search' => 'capek kniha', 'sortBy' => 'publicationYear', 'sortDirection' => 'desc'];
        $first = $this->get($filter + ['pageSize' => 100]);
        $last = $this->get($filter + ['pageSize' => 100, 'page' => 2]);
        $print = $this->get($filter + ['page' => 2, 'pageSize' => 1], path: '/api/books/print');

        self::assertCount(101, $print['items']);
        self::assertSame(['items' => array_merge($first['items'], $last['items'])], $print);
    }

    /** The static route must win over the ID route and reuse catalog validation. */
    public function testPrintEmptyCatalogAndInvalidSort(): void
    {
        self::assertSame(['items' => []], $this->get([], path: '/api/books/print'));
        $problem = $this->get(['sortDirection' => 'invalid'], 422, '/api/books/print');
        self::assertSame(['sortDirection' => ['INVALID_CHOICE']], $problem['errors']);
    }
}
