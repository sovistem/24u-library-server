<?php
declare(strict_types=1);

namespace Library\Tests\Integration;

use DI\Container;
use Library\Auth\SessionService;
use Library\Auth\TokenPair;
use Library\Bootstrap\ApplicationFactory;
use Library\Database\PdoFactory;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\TestConfiguration;
use Library\Users\AdminRepository;
use Monolog\Handler\TestHandler;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/** Verify the protected multipart route and observe committed results on a separate connection. */
final class ImportBooksTest extends TestCase
{
    private App $app;
    private PDO $observer;
    private string $userId;
    private TokenPair $pair;

    /** Give every batch its own author marker and a committed access token. */
    protected function setUp(): void
    {
        $options = IntegrationDatabase::options();
        $this->observer = PdoFactory::create($options);
        $this->app = ApplicationFactory::fromConfiguration(TestConfiguration::create(database: $options));
        $container = $this->app->getContainer();
        $this->userId = Uuid::uuid7()->toString();
        $container->get(AdminRepository::class)->insertUser($this->userId, 'import-test', 'Test', 'User');
        $this->pair = $container->get(SessionService::class)->start($this->userId);
    }

    /** Remove only rows created by this test, including its session via cascade. */
    protected function tearDown(): void
    {
        if (isset($this->observer, $this->userId)) {
            $this->observer->prepare('DELETE FROM books WHERE author_family_name = ?')->execute([$this->userId]);
            $this->observer->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);
        }
    }

    /** Keep identity stable across imports while allowing a different annotation. */
    private function book(string $title, string $annotation = 'first'): array
    {
        return [
            'title' => $title,
            'author' => ['familyName' => $this->userId],
            'publicationYear' => 1995,
            'annotation' => $annotation,
        ];
    }

    /** Submit a JSON file using Bearer alone, without a CSRF header or ambient cookies. */
    private function request(array $books): ServerRequestInterface
    {
        $json = json_encode(['schemaVersion' => 1, 'books' => $books], JSON_THROW_ON_ERROR);
        $file = new UploadedFile((new StreamFactory())->createStream($json), 'books.json', 'application/json', strlen($json));

        return (new ServerRequestFactory())->createServerRequest('POST', '/api/books/import')
            ->withHeader('Authorization', 'Bearer ' . $this->pair->access())
            ->withHeader('Content-Type', 'multipart/form-data; boundary=test')
            ->withUploadedFiles(['file' => $file]);
    }

    /** Observe the saved values outside the transaction to catch missing commits. */
    private function saved(): array
    {
        $query = $this->observer->prepare('SELECT title, annotation FROM books WHERE author_family_name = ? ORDER BY title');
        $query->execute([$this->userId]);

        return $query->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** The first valid item wins, duplicates do not interrupt later inserts, and replay changes nothing. */
    public function testMixedBatchAndReplay(): void
    {
        $items = [
            $this->book('Duna') + ['rating' => 4.49],
            $this->book('  Duna '),
            $this->book('DUNA', 'replacement'),
            $this->book('Hobit'),
        ];
        foreach ([[2, 1], [0, 3]] as [$new, $duplicates]) {
            $response = $this->app->handle($this->request($items));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
            self::assertSame([
                'totalItems' => 4,
                'importedItems' => $new,
                'duplicateItems' => $duplicates,
                'invalidItems' => 1,
                'errors' => [['index' => 0, 'code' => 'VALIDATION_FAILED', 'errors' => ['rating' => ['INVALID_STEP']]]],
            ], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));
            self::assertSame(['Duna' => 'first', 'Hobit' => 'first'], $this->saved());
        }
    }

    /** An empty array and a batch of invalid items both complete without writing any records. */
    public function testNoCandidates(): void
    {
        foreach ([[], [null, false]] as $items) {
            $response = $this->app->handle($this->request($items));
            self::assertSame(200, $response->getStatusCode());
            $result = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(count($items), $result['totalItems']);
            self::assertSame(count($items), $result['invalidItems']);
            self::assertCount(count($items), $result['errors']);
            self::assertSame(0, $result['importedItems']);
            self::assertSame(0, $result['duplicateItems']);
        }
        self::assertSame([], $this->saved());
    }

    /** A cookie cannot authorize an upload and authentication must precede validation. */
    public function testBearerRequired(): void
    {
        $request = $this->request([$this->book('Duna')]);
        $cookie = $request->withoutHeader('Authorization')
            ->withCookieParams(['library_refresh_token' => $this->pair->refresh()]);
        self::assertSame(401, $this->app->handle($cookie->withUploadedFiles([]))->getStatusCode());
        self::assertSame(401, $this->app->handle($cookie)->getStatusCode());
        self::assertSame(422, $this->app->handle($request->withUploadedFiles([]))->getStatusCode());
        $this->app->getContainer()->get(SessionService::class)->logout(null, $this->pair->access());
        self::assertSame(401, $this->app->handle($request)->getStatusCode());
        self::assertSame([], $this->saved());
    }

    /** Release both real transactions only after each holds its first two book identities. */
    private function concurrentImports(array $left, array $right): array
    {
        $workers = [];
        $results = [];
        $exits = [];
        try {
            foreach ([$left, $right] as $books) {
                $process = proc_open(
                    [PHP_BINARY, __DIR__ . '/../Support/importBooks.php'],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
                    $pipes
                );
                self::assertIsResource($process);
                $workers[] = [$process, $pipes[0], $pipes[1]];
                stream_set_timeout($pipes[1], 15);
                $json = json_encode(['schemaVersion' => 1, 'books' => $books], JSON_THROW_ON_ERROR);
                fwrite($pipes[0], $this->pair->access() . "\n" . $json . "\n");
            }
            foreach ($workers as [, , $out]) {
                self::assertSame("ready\n", fgets($out));
            }
            foreach ($workers as [, $in]) {
                fwrite($in, "go\n");
            }
            foreach ($workers as [, , $out]) {
                $line = fgets($out);
                self::assertIsString($line);
                $result = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                self::assertFalse($result['inTransaction']);
                $results[] = $result;
            }
        } finally {
            foreach ($workers as [, $in]) {
                fclose($in);
            }
            foreach ($workers as [$process, , $out]) {
                fclose($out);
                $exits[] = proc_close($process);
            }
        }
        self::assertSame([0, 0], $exits);

        return $results;
    }

    /** The shared title is inserted exactly once, with its winning annotation preserved. */
    public function testConcurrentImports(): void
    {
        $results = $this->concurrentImports(
            [$this->book('A'), $this->book('B'), $this->book('Shared', 'left')],
            [$this->book('C'), $this->book('D'), $this->book(' SHARED ', 'right')]
        );
        self::assertSame([200, 200], array_column($results, 'status'));
        $bodies = array_column($results, 'body');
        self::assertEqualsCanonicalizing([2, 3], array_column($bodies, 'importedItems'));
        foreach ($bodies as $body) {
            self::assertSame(3 - $body['importedItems'], $body['duplicateItems']);
            self::assertSame(0, $body['invalidItems']);
        }
        $saved = $this->saved();
        self::assertCount(5, $saved);
        if ($bodies[0]['importedItems'] === 3) {
            self::assertSame('left', $saved['Shared']);
        } else {
            self::assertSame('right', $saved['SHARED']);
        }
    }

    /** Opposite lock order creates a real deadlock. The victim must also lose its private first row. */
    public function testConcurrentDeadlock(): void
    {
        $results = $this->concurrentImports(
            [$this->book('Left'), $this->book('A'), $this->book('B')],
            [$this->book('Right'), $this->book('B'), $this->book('A')]
        );
        self::assertEqualsCanonicalizing([200, 503], array_column($results, 'status'));
        $winner = $results[0]['status'] === 200 ? 0 : 1;
        self::assertSame(3, $results[$winner]['body']['importedItems']);
        $failure = $results[1 - $winner]['body'];
        self::assertSame('SERVICE_UNAVAILABLE', $failure['code']);
        self::assertArrayNotHasKey('importedItems', $failure);
        $marker = $winner === 0 ? 'Left' : 'Right';
        self::assertSame(['A' => 'first', 'B' => 'first', $marker => 'first'], $this->saved());
    }

    /** Log counts only after commit, keeping uploaded values and credentials out of every record. */
    public function testImportLogging(): void
    {
        $handler = new TestHandler();
        $this->app->getContainer()->get(LoggerInterface::class)->setHandlers([$handler]);
        $title = bin2hex(random_bytes(12));
        $annotation = bin2hex(random_bytes(12));
        $invalid = bin2hex(random_bytes(12));
        $book = $this->book($title, $annotation);
        $request = $this->request([$book, $book, $invalid])
            ->withHeader('Cookie', 'library_refresh_token=' . $this->pair->refresh());
        self::assertSame(200, $this->app->handle($request)->getStatusCode());
        self::assertSame(422, $this->app->handle($request->withUploadedFiles([]))->getStatusCode());

        $records = $handler->getRecords();
        $logs = json_encode($records, JSON_THROW_ON_ERROR);
        foreach ([$title, $annotation, $invalid, 'books.json', $this->pair->access(), $this->pair->refresh()] as $value) {
            self::assertFalse(str_contains($logs, $value));
        }
        $summaries = array_filter($records, static fn ($record) => $record->message === 'Book import completed');
        self::assertCount(1, $summaries);
        self::assertSame([
            'userId' => $this->userId, 'totalItems' => 3, 'importedItems' => 1,
            'duplicateItems' => 1, 'invalidItems' => 1,
        ], reset($summaries)->context);
    }

    /** Fail the second insert after a real write, checking rollback, error mapping and absence of retries. */
    #[DataProvider('writeFailures')]
    public function testRollback(int $driverCode, int $status, string $code): void
    {
        $options = IntegrationDatabase::options();
        $app = ApplicationFactory::fromConfiguration(TestConfiguration::create(database: $options));
        $db = new class ($options->dsn(), $options->username, $options->password()) extends PDO {
            public int $inserts = 0;
            public int $driverCode;

            /** Inject a driver error only after the first statement has executed in MariaDB. */
            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_starts_with($query, 'INSERT INTO books') && ++$this->inserts === 2) {
                    $failure = new PDOException('Synthetic failure');
                    $failure->errorInfo = ['HY000', $this->driverCode, 'Synthetic failure'];
                    throw $failure;
                }

                return parent::prepare($query, $options);
            }
        };
        $db->driverCode = $driverCode;
        $container = $app->getContainer();
        if (!$container instanceof Container) {
            self::fail('Expected the PHP-DI container.');
        }
        $container->set(PDO::class, $db);
        $handler = new TestHandler();
        $app->getContainer()->get(LoggerInterface::class)->setHandlers([$handler]);
        $response = $app->handle($this->request([$this->book('Duna'), $this->book('Hobit')]));
        self::assertFalse($handler->hasInfo('Book import completed'));
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $problem = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($code, $problem['code']);
        self::assertArrayNotHasKey('importedItems', $problem);
        self::assertSame(2, $db->inserts);
        self::assertFalse($db->inTransaction());
        self::assertSame([], $this->saved());
    }

    /** Only the specific MariaDB deadlock error should yield a temporary failure. */
    public static function writeFailures(): iterable
    {
        yield 'deadlock' => [1213, 503, 'SERVICE_UNAVAILABLE'];
        yield 'other database failure' => [4025, 500, 'INTERNAL_SERVER_ERROR'];
    }
}
