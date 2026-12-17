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
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Verify authenticated hard deletion and its committed effect on the public catalog. */
final class DeleteBookTest extends TestCase
{
    private App $app;
    private PDO $db;
    private CatalogRepository $observer;
    private string $userId;
    private string $id;
    private string $otherId;
    private TokenPair $pair;

    /** Similar books with distinct IDs expose accidental deletion by title or author. */
    protected function setUp(): void
    {
        $options = IntegrationDatabase::options();
        $this->app = ApplicationFactory::fromConfiguration(TestConfiguration::create(database: $options));
        $container = $this->app->getContainer();
        $this->db = PdoFactory::create($options);
        $this->observer = new CatalogRepository($this->db);
        $this->userId = Uuid::uuid7()->toString();
        $this->id = Uuid::uuid7()->toString();
        $this->otherId = Uuid::uuid7()->toString();
        $container->get(AdminRepository::class)->insertUser($this->userId, 'delete-test', 'Test', 'User');
        $this->pair = $container->get(SessionService::class)->start($this->userId);
        $this->observer->insert($this->id, new BookWrite('Duna', 'Frank', 'Herbert', 1965, null, 4.5));
        $this->observer->insert($this->otherId, new BookWrite('Duna', 'Frank', 'Herbert', 1966, null, 5));
    }

    /** Clean up only the test fixtures, including any book that survived a rejected request. */
    protected function tearDown(): void
    {
        if (isset($this->db, $this->id, $this->otherId, $this->userId)) {
            $this->db->prepare('DELETE FROM books WHERE id IN (?, ?)')->execute([$this->id, $this->otherId]);
            $this->db->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);
        }
    }

    /** DELETE is a Bearer-only operation with no request body. */
    private function request(string $id): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('DELETE', '/api/books/' . $id)
            ->withHeader('Authorization', 'Bearer ' . $this->pair->access());
    }

    /** Verify that rejected operations use the correlated Problem Details contract. */
    private function reject(ServerRequestInterface $request, int $status, string $code): void
    {
        $response = $this->app->handle($request);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $problem = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($code, $problem['code']);
        self::assertSame($response->getHeaderLine('X-Request-ID'), $problem['requestId']);
    }

    /** A replay must not affect another edition or create a second success log. */
    public function testDeleteAndReplay(): void
    {
        $handler = new TestHandler();
        $this->app->getContainer()->get(LoggerInterface::class)->setHandlers([$handler]);
        $other = $this->observer->findById($this->otherId);
        $request = $this->request($this->id);
        $response = $this->app->handle($request);
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertFalse($response->hasHeader('Content-Type'));
        self::assertNull($this->observer->findById($this->id));
        $this->reject($request, 404, 'NOT_FOUND');
        $get = (new ServerRequestFactory())->createServerRequest('GET', '/api/books/' . $this->id);
        $this->reject($get, 404, 'NOT_FOUND');
        self::assertSame($other, $this->observer->findById($this->otherId));
        $logs = array_filter($handler->getRecords(), static fn ($record) => $record->message === 'Book deleted');
        self::assertCount(1, $logs);
        self::assertSame(['bookId' => $this->id, 'userId' => $this->userId], reset($logs)->context);
    }

    /** Malformed, wrong-version and unknown UUIDs must all leave the stored row intact. */
    public function testUnknownId(): void
    {
        $original = $this->observer->findById($this->id);
        foreach (['bad-id', Uuid::uuid4()->toString(), Uuid::uuid7()->toString()] as $id) {
            $this->reject($this->request($id), 404, 'NOT_FOUND');
        }
        self::assertSame($original, $this->observer->findById($this->id));
    }

    /** Authentication precedes ID validation and cannot fall back to a refresh cookie. */
    public function testAuthenticationRequired(): void
    {
        $original = $this->observer->findById($this->id);
        $request = $this->request($this->id);
        $this->reject($this->request('bad-id')->withoutHeader('Authorization'), 401, 'UNAUTHORIZED');
        $cookie = $request->withoutHeader('Authorization')
            ->withCookieParams(['library_refresh_token' => $this->pair->refresh()]);
        $this->reject($cookie, 401, 'UNAUTHORIZED');
        $this->app->getContainer()->get(SessionService::class)->logout(null, $this->pair->access());
        $this->reject($request, 401, 'UNAUTHORIZED');
        self::assertSame($original, $this->observer->findById($this->id));
    }
}
