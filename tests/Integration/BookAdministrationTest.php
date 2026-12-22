<?php
declare(strict_types=1);

namespace Library\Tests\Integration;

use Library\Auth\SessionService;
use Library\Auth\TokenPair;
use Library\Books\BookWrite;
use Library\Books\CatalogRepository;
use Library\Bootstrap\ApplicationFactory;
use Library\Database\PdoFactory;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\TestConfiguration;
use Library\Users\AdminRepository;
use Monolog\Handler\TestHandler;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/** Check the shared authorization boundary and competing writes through Slim and MariaDB. */
final class BookAdministrationTest extends TestCase
{
    private App $app;
    private PDO $db;
    private string $userId;
    private string $id;
    private TokenPair $pair;

    /** Use a separate database connection for observing commits and holding a row lock. */
    protected function setUp(): void
    {
        $options = IntegrationDatabase::options();
        $this->app = ApplicationFactory::fromConfiguration(TestConfiguration::create(database: $options));
        $container = $this->app->getContainer();
        $this->db = PdoFactory::create($options);
        $this->userId = Uuid::uuid7()->toString();
        $this->id = Uuid::uuid7()->toString();
        $container->get(AdminRepository::class)->insertUser($this->userId, 'book-admin-test', 'Test', 'User');
        $this->pair = $container->get(SessionService::class)->start($this->userId);
        (new CatalogRepository($this->db))->insert($this->id, new BookWrite('Base', '', $this->userId, 1999, null, null));
    }

    /** The unique family name also identifies rows with server-generated IDs. */
    protected function tearDown(): void
    {
        if (isset($this->db, $this->userId)) {
            $this->db->prepare('DELETE FROM books WHERE author_family_name = ?')->execute([$this->userId]);
            $this->db->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);
        }
    }

    /** Keep each payload distinct so all four writes can succeed in one session. */
    private function book(string $title): array
    {
        return [
            'title' => $title, 'author' => ['familyName' => $this->userId],
            'publicationYear' => 2000, 'annotation' => 'Private note ' . $title,
        ];
    }

    /** Rebuild streams on every pass to avoid a consumed body masking an authentication bug. */
    private function writes(): array
    {
        $requests = new ServerRequestFactory();
        $streams = new StreamFactory();
        $batch = json_encode(['schemaVersion' => 1, 'books' => [$this->book('Fixture import')]], JSON_THROW_ON_ERROR);
        $path = '/api/books/' . $this->id;

        return [
            'create' => $requests->createServerRequest('POST', '/api/books')
                ->withHeader('Content-Type', 'application/json')
                ->withBody($streams->createStream(json_encode($this->book('Fixture create'), JSON_THROW_ON_ERROR))),
            'import' => $requests->createServerRequest('POST', '/api/books/import')
                ->withHeader('Content-Type', 'multipart/form-data; boundary=test')
                ->withUploadedFiles(['file' => new UploadedFile($streams->createStream($batch))]),
            'update' => $requests->createServerRequest('PUT', $path)
                ->withHeader('Content-Type', 'application/json')
                ->withBody($streams->createStream(json_encode($this->book('Fixture update'), JSON_THROW_ON_ERROR))),
            'delete' => $requests->createServerRequest('DELETE', $path),
        ];
    }

    /** Even a valid refresh cookie cannot rescue a rejected Bearer token. */
    private function assertDenied(string $access, string $refresh): void
    {
        foreach ($this->writes() as $name => $request) {
            $response = $this->app->handle($request->withHeader('Authorization', 'Bearer ' . $access)
                ->withCookieParams(['library_refresh_token' => $refresh]));
            self::assertSame(401, $response->getStatusCode(), $name);
            self::assertSame('Bearer realm="library", error="invalid_token"', $response->getHeaderLine('WWW-Authenticate'));
            self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
            $problem = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('UNAUTHORIZED', $problem['code']);
            self::assertSame($response->getHeaderLine('X-Request-ID'), $problem['requestId']);
        }
        $rows = $this->db->prepare('SELECT id, title FROM books WHERE author_family_name = ?');
        $rows->execute([$this->userId]);
        self::assertSame([$this->id => 'Base'], $rows->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** Exercise expiry, replacement of a live token and logout independently. */
    public function testInvalidCredentialsCannotWrite(): void
    {
        $sessions = $this->app->getContainer()->get(SessionService::class);
        $this->assertDenied($this->pair->refresh(), $this->pair->refresh());
        $this->db->prepare('UPDATE auth_sessions SET access_token_expires_at = UTC_TIMESTAMP(6) WHERE user_id = ?')
            ->execute([$this->userId]);
        $this->assertDenied($this->pair->access(), $this->pair->refresh());
        $live = $sessions->start($this->userId);
        $new = $sessions->refresh($live->refresh());
        self::assertNotNull($new);
        $this->assertDenied($live->access(), $new->refresh());
        $sessions->logout($new->refresh());
        $this->assertDenied($new->access(), $new->refresh());
    }

    /** A rotated access token allows every write without exposing credentials or book text in logs. */
    public function testRotatedAccessAndAuditLog(): void
    {
        $container = $this->app->getContainer();
        $new = $container->get(SessionService::class)->refresh($this->pair->refresh());
        self::assertNotNull($new);
        $handler = new TestHandler();
        $container->get(LoggerInterface::class)->setHandlers([$handler]);
        $created = null;
        $expected = ['create' => 201, 'import' => 200, 'update' => 200, 'delete' => 204];
        foreach ($this->writes() as $name => $request) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $new->access())
                ->withHeader('Cookie', 'library_refresh_token=' . $new->refresh());
            $response = $this->app->handle($request);
            self::assertSame($expected[$name], $response->getStatusCode(), $name);
            if ($name === 'create') {
                $created = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['id'];
            }
        }
        $logs = json_encode($handler->getRecords(), JSON_THROW_ON_ERROR);
        foreach ([$new->access(), $new->refresh(), 'Fixture ', 'Private note'] as $value) {
            self::assertFalse(str_contains($logs, $value));
        }
        $events = [];
        foreach ($handler->getRecords() as $record) {
            if (in_array($record->message, ['Book created', 'Book updated', 'Book deleted'], true)) {
                $events[] = [$record->message, $record->context];
            }
        }
        self::assertSame([
            ['Book created', ['bookId' => $created, 'userId' => $this->userId]],
            ['Book updated', ['bookId' => $this->id, 'userId' => $this->userId]],
            ['Book deleted', ['bookId' => $this->id, 'userId' => $this->userId]],
        ], $events);
    }

    /** Release the row only once MariaDB sees both independent requests competing for it. */
    private function compete(string $first, string $second): array
    {
        $workers = [];
        $connections = [];
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare('SELECT id FROM books WHERE id = ? FOR UPDATE');
            $lock->execute([$this->id]);
            self::assertSame($this->id, $lock->fetchColumn());
            foreach ([$first, $second] as $index => $method) {
                $process = proc_open([PHP_BINARY, __DIR__ . '/../Support/bookWrite.php', $method, $this->id],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                $workers[] = [$process, $pipes[1]];
                fwrite($pipes[0], $this->pair->access() . PHP_EOL);
                if ($method === 'PUT') {
                    fwrite($pipes[0], json_encode($this->book("Edit $index"), JSON_THROW_ON_ERROR));
                }
                fclose($pipes[0]);
                $connections[] = (int) fgets($pipes[1]);
            }
            $pending = $this->db->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST
                WHERE ID IN (?, ?) AND (INFO LIKE '%FOR UPDATE%' OR INFO LIKE 'DELETE FROM books%')");
            $deadline = microtime(true) + 5;
            do {
                $pending->execute($connections);
                $waiting = $pending->fetchColumn();
                if ($waiting === 2) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
        } finally {
            $this->db->rollBack();
            foreach ($workers as [$process, $output]) {
                $results[] = stream_get_contents($output);
                fclose($output);
                $exits[] = proc_close($process);
            }
        }
        self::assertSame(2, $waiting);
        self::assertSame([0, 0], $exits);

        return array_map(static fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $results);
    }

    /** Each editor sees its own complete write even if the other editor immediately replaces it. */
    public function testConcurrentUpdates(): void
    {
        $results = $this->compete('PUT', 'PUT');
        foreach ($results as $index => $result) {
            self::assertSame(200, $result['status']);
            self::assertSame("Edit $index", $result['body']['title']);
            self::assertSame("Private note Edit $index", $result['body']['annotation']);
        }
        $saved = (new CatalogRepository($this->db))->findById($this->id);
        self::assertContainsEquals($saved, array_column($results, 'body'));
    }

    /** Exactly one competing deletion can remove the row. */
    public function testConcurrentDeletes(): void
    {
        $results = $this->compete('DELETE', 'DELETE');
        self::assertEqualsCanonicalizing([204, 404], array_column($results, 'status'));
        self::assertNull((new CatalogRepository($this->db))->findById($this->id));
    }

    /** An update arriving after a delete must never recreate the book. */
    public function testConcurrentUpdateAndDelete(): void
    {
        [$update, $delete] = $this->compete('PUT', 'DELETE');
        self::assertContains($update['status'], [200, 404]);
        self::assertSame(204, $delete['status']);
        self::assertNull((new CatalogRepository($this->db))->findById($this->id));
    }
}
