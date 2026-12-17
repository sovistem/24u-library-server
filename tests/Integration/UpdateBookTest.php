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
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Ramsey\Uuid\Uuid;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Exercise full book replacement through Slim and observe committed changes independently. */
final class UpdateBookTest extends TestCase
{
    private App $app;
    private PDO $db;
    private CatalogRepository $observer;
    private string $userId;
    private string $id;
    private string $otherId;
    private TokenPair $pair;
    private array $original;

    /** Seed all optional fields so that omissions have a visible effect. */
    protected function setUp(): void
    {
        $options = IntegrationDatabase::options();
        $this->app = ApplicationFactory::fromConfiguration(TestConfiguration::create(database: $options));
        $container = $this->app->getContainer();
        $this->db = $container->get(PDO::class);
        $this->observer = new CatalogRepository(PdoFactory::create($options));
        $this->userId = Uuid::uuid7()->toString();
        $this->id = Uuid::uuid7()->toString();
        $this->otherId = Uuid::uuid7()->toString();
        $container->get(AdminRepository::class)->insertUser($this->userId, 'update-test', 'Test', 'User');
        $this->pair = $container->get(SessionService::class)->start($this->userId);
        $this->original = $this->observer->insert(
            $this->id, new BookWrite('Duna', 'Frank', 'Herbert', 1965, 'Original', 4.5)
        );
    }

    /** The service commits its own transaction so cleanup targets fixture IDs only. */
    protected function tearDown(): void
    {
        if (isset($this->db, $this->userId, $this->id, $this->otherId)) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->db->prepare('DELETE FROM books WHERE id IN (?, ?)')->execute([$this->id, $this->otherId]);
            $this->db->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);
        }
    }

    /** Send either a structured replacement or intentionally malformed JSON. */
    private function request(array|string $input, ?string $id = null): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/api/books/' . ($id ?? $this->id))
            ->withHeader('Authorization', 'Bearer ' . $this->pair->access())
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
        $request->getBody()->write(is_string($input) ? $input : json_encode($input, JSON_THROW_ON_ERROR));

        return $request;
    }

    /** Successful responses must reflect the committed row including UTC timestamps. */
    private function replace(array $input): array
    {
        $response = $this->app->handle($this->request($input));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        // JSON serializes whole-star ratings such as 5.0 as 5.
        $json = (string) $response->getBody();
        self::assertSame(json_encode($this->observer->findById($this->id), JSON_THROW_ON_ERROR), $json);
        $detail = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($this->db->inTransaction());

        return $detail;
    }

    /** Failed replacements must leave the entire original row intact and release locks. */
    private function reject(ServerRequestInterface $request, int $status, string $code): void
    {
        $response = $this->app->handle($request);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $problem = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($code, $problem['code']);
        self::assertSame($response->getHeaderLine('X-Request-ID'), $problem['requestId']);
        self::assertFalse($this->db->inTransaction());
        self::assertSame($this->original, $this->observer->findById($this->id));
    }

    /** Normalize replacements, clear omitted fields and leave updatedAt stable on replay. */
    public function testFullReplacementAndReplay(): void
    {
        $input = ['title' => ' Bílá   nemoc ', 'author' => ['familyName' => ' Čapek '], 'publicationYear' => 1937];
        $detail = $this->replace($input);
        self::assertSame($this->id, $detail['id']);
        self::assertSame($this->original['createdAt'], $detail['createdAt']);
        self::assertGreaterThan($this->original['updatedAt'], $detail['updatedAt']);
        self::assertSame('Bílá nemoc', $detail['title']);
        self::assertSame(['givenNames' => '', 'familyName' => 'Čapek'], $detail['author']);
        self::assertSame(1937, $detail['publicationYear']);
        self::assertNull($detail['annotation']);
        self::assertNull($detail['rating']);
        self::assertSame($detail, $this->replace($input));
    }

    /** Own identity is allowed and case-only edits must survive the case-insensitive unique index. */
    public function testSameIdentity(): void
    {
        $input = ['title' => 'Duna', 'author' => $this->original['author'], 'publicationYear' => 1965,
            'annotation' => "Nový text\nOdstavec", 'rating' => 5];
        $detail = $this->replace($input);
        self::assertSame(5, $detail['rating']);
        self::assertSame($detail, $this->replace($input));
        self::assertSame($input['annotation'], $detail['annotation']);
        $input['title'] = 'DUNA';
        self::assertSame('DUNA', $this->replace($input)['title']);
        $input['author']['givenNames'] = ' F. ';
        $input['rating'] = null;
        $input['annotation'] = null;
        $detail = $this->replace($input);
        self::assertSame('F.', $detail['author']['givenNames']);
        self::assertNull($detail['rating']);
        self::assertNull($detail['annotation']);
    }

    /** A conflict on the normalized four-column key must preserve both books. */
    public function testDuplicateRollback(): void
    {
        $other = $this->observer->insert($this->otherId, new BookWrite('Bílá nemoc', '', 'Čapek', 1937, null, null));
        $input = ['title' => 'BÍLÁ  NEMOC', 'author' => ['familyName' => 'čapek'], 'publicationYear' => 1937];
        $this->reject($this->request($input), 409, 'DUPLICATE_BOOK');
        self::assertSame($other, $this->observer->findById($this->otherId));
        $input['author']['familyName'] = 'Capek';
        self::assertSame('Capek', $this->replace($input)['author']['familyName']);
    }

    /** Reject invalid IDs, unknown books, unsupported media and attempts to write server fields. */
    public function testInvalidReplacement(): void
    {
        $input = ['title' => 'New', 'author' => ['familyName' => 'Test'], 'publicationYear' => 2020];
        foreach (['bad-id', Uuid::uuid4()->toString(), $this->otherId] as $id) {
            $this->reject($this->request($input, $id), 404, 'NOT_FOUND');
        }
        self::assertNull($this->observer->findById($this->otherId));
        $this->reject($this->request('{'), 400, 'INVALID_JSON');
        $this->reject($this->request($input)->withHeader('Content-Type', 'text/plain'), 415, 'UNSUPPORTED_MEDIA_TYPE');
        $this->reject($this->request(['title' => 'Partial']), 422, 'VALIDATION_FAILED');
        $this->reject($this->request($input + ['rating' => 4.49]), 422, 'VALIDATION_FAILED');
        $this->reject($this->request($this->original), 422, 'VALIDATION_FAILED');
    }

    /** Authenticate before checking UUID or JSON, including when a valid refresh cookie is present. */
    public function testAuthenticationRequired(): void
    {
        $input = ['title' => 'New', 'author' => ['familyName' => 'Test'], 'publicationYear' => 2020];
        $this->reject($this->request('{', 'bad-id')->withoutHeader('Authorization'), 401, 'UNAUTHORIZED');
        $cookie = $this->request($input)->withoutHeader('Authorization')
            ->withCookieParams(['library_refresh_token' => $this->pair->refresh()]);
        $this->reject($cookie, 401, 'UNAUTHORIZED');
        $this->app->getContainer()->get(SessionService::class)->logout(null, $this->pair->access());
        $this->reject($this->request($input), 401, 'UNAUTHORIZED');
    }
}
