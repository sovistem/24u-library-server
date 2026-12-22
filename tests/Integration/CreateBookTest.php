<?php
declare(strict_types=1);

namespace Library\Tests\Integration;

use Library\Auth\SessionService;
use Library\Auth\TokenPair;
use Library\Books\BookWrite;
use Library\Books\CatalogRepository;
use Library\Bootstrap\ApplicationFactory;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\UuidAssertions;
use Library\Tests\Support\TestConfiguration;
use Library\Users\AdminRepository;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Ramsey\Uuid\Uuid;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Exercise authenticated creation through Slim against disposable MariaDB. */
final class CreateBookTest extends TestCase
{
    private const string BODY = '{"title":"  Bílá   nemoc ","author":{"familyName":" Čapek "},"publicationYear":1937}';

    private App $app;
    private PDO $db;
    private string $userId;
    private TokenPair $pair;

    /** Establish the session before opening a rollback scope for book writes. */
    protected function setUp(): void
    {
        $config = TestConfiguration::create(database: IntegrationDatabase::options());
        $this->app = ApplicationFactory::fromConfiguration($config);
        $container = $this->app->getContainer();
        $this->db = $container->get(PDO::class);
        $this->userId = Uuid::uuid7()->toString();
        $container->get(AdminRepository::class)->insertUser($this->userId, 'create-book-test', 'Test', 'User');
        $this->pair = $container->get(SessionService::class)->start($this->userId);
        $this->db->beginTransaction();
    }

    /** Discard books and cascade deletion of the test user's session. */
    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->rollBack();
        }
        if (isset($this->db, $this->userId)) {
            $this->db->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);
        }
    }

    /** Bearer-only writes need neither a browser cookie nor a CSRF header. */
    private function request(string $body = self::BODY): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/books')
            ->withHeader('Authorization', 'Bearer ' . $this->pair->access())
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
        $request->getBody()->write($body);

        return $request;
    }

    /** Verify safe, correlated errors and ensure failed writes never advertise a resource. */
    private function problem(ServerRequestInterface $request, int $status, string $code): array
    {
        $response = $this->app->handle($request);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertFalse($response->hasHeader('Location'));
        $problem = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($code, $problem['code']);
        self::assertSame($response->getHeaderLine('X-Request-ID'), $problem['requestId']);

        return $problem;
    }

    /** The returned location must serve the exact normalized detail without authentication. */
    public function testCreatedDetail(): void
    {
        $body = json_decode(self::BODY);
        $body->author->givenNames = '  Karel ';
        $body->rating = 4.5;
        $body->annotation = "Text <b> & ' \nDruhý řádek";
        $response = $this->app->handle($this->request(json_encode($body, JSON_THROW_ON_ERROR)));
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $detail = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        UuidAssertions::assertVersion7($detail['id']);
        self::assertSame('Bílá nemoc', $detail['title']);
        self::assertSame(['givenNames' => 'Karel', 'familyName' => 'Čapek'], $detail['author']);
        self::assertSame(1937, $detail['publicationYear']);
        self::assertSame(4.5, $detail['rating']);
        self::assertSame($body->annotation, $detail['annotation']);
        self::assertMatchesRegularExpression('/T\d\d:\d\d:\d\d\.\d{6}Z$/', $detail['createdAt']);
        self::assertSame($detail['createdAt'], $detail['updatedAt']);
        $location = $response->getHeaderLine('Location');
        self::assertSame('/api/books/' . $detail['id'], $location);
        $get = $this->app->handle((new ServerRequestFactory())->createServerRequest('GET', $location));
        self::assertSame(200, $get->getStatusCode());
        self::assertSame($detail, json_decode((string) $get->getBody(), true, flags: JSON_THROW_ON_ERROR));
    }

    /** Authenticate before parsing the body and refuse refresh cookies and revoked access. */
    public function testAuthenticationRequired(): void
    {
        $this->problem($this->request('{')->withoutHeader('Authorization'), 401, 'UNAUTHORIZED');
        $this->problem($this->request()->withoutHeader('Authorization')
            ->withCookieParams(['library_refresh_token' => $this->pair->refresh()]), 401, 'UNAUTHORIZED');
        $this->app->getContainer()->get(SessionService::class)->logout(null, $this->pair->access());
        $this->problem($this->request(), 401, 'UNAUTHORIZED');
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM books')->fetchColumn());
    }

    /** Keep media, syntax and field errors separate and reject client-selected IDs. */
    public function testInvalidInput(): void
    {
        $this->problem($this->request()->withHeader('Content-Type', 'text/plain'), 415, 'UNSUPPORTED_MEDIA_TYPE');
        $this->problem($this->request('{'), 400, 'INVALID_JSON');
        $problem = $this->problem($this->request('{"id":null,"rating":4.49}'), 422, 'VALIDATION_FAILED');
        self::assertSame(['UNKNOWN_FIELD'], $problem['errors']['book']);
        self::assertSame(['INVALID_STEP'], $problem['errors']['rating']);
        self::assertSame(['REQUIRED'], $problem['errors']['title']);
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM books')->fetchColumn());
    }

    /** Case and whitespace collapse, accents remain significant and duplicates never overwrite data. */
    public function testDuplicateIdentity(): void
    {
        $first = $this->app->handle($this->request());
        self::assertSame(201, $first->getStatusCode());
        $original = json_decode((string) $first->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('', $original['author']['givenNames']);
        self::assertNull($original['annotation']);
        self::assertNull($original['rating']);
        $body = '{"title":"BÍLÁ NEMOC","author":{"givenNames":null,"familyName":"čapek"},'
            . '"publicationYear":1937,"rating":5,"annotation":"changed"}';
        $this->problem($this->request($body), 409, 'DUPLICATE_BOOK');
        $catalog = $this->app->getContainer()->get(CatalogRepository::class);
        self::assertSame($original, $catalog->findById($original['id']));
        $other = $this->app->handle($this->request(str_replace('čapek', 'Capek', $body)));
        self::assertSame(201, $other->getStatusCode());
    }

    /** A primary key collision must propagate instead of being reported as a duplicate book. */
    public function testOtherConstraintErrorsPropagate(): void
    {
        $catalog = $this->app->getContainer()->get(CatalogRepository::class);
        $id = Uuid::uuid7()->toString();
        $catalog->insert($id, new BookWrite('First', '', 'Test', 2020, null, null));
        $this->expectException(PDOException::class);
        $catalog->insert($id, new BookWrite('Second', '', 'Test', 2020, null, null));
    }
}
