<?php
declare(strict_types=1);

namespace Library\Tests\Integration;

use Library\Auth\SessionService;
use Library\Bootstrap\ApplicationFactory;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\TestConfiguration;
use Library\Users\AdminRepository;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Ramsey\Uuid\Uuid;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Exercise logout through Slim with real session state in the disposable database. */
final class LogoutTest extends TestCase
{
    private App $app;
    private PDO $db;
    private SessionService $sessions;
    private string $userId;
    private ServerRequestInterface $request;

    /** Start with a trusted request and no ambient credentials. */
    protected function setUp(): void
    {
        $config = TestConfiguration::create(database: IntegrationDatabase::options());
        $this->app = ApplicationFactory::fromConfiguration($config);
        $container = $this->app->getContainer();
        $this->db = $container->get(PDO::class);
        $this->userId = Uuid::uuid7()->toString();
        $container->get(AdminRepository::class)->insertUser($this->userId, 'logout-test', 'Test', 'User');
        $this->sessions = $container->get(SessionService::class);
        $this->request = (new ServerRequestFactory())->createServerRequest('POST', '/api/auth/logout')
            ->withHeader('Origin', 'https://library.test')
            ->withHeader('X-CSRF-Protection', '1');
    }

    /** Cascade cleanup to the committed sessions and their refresh history. */
    protected function tearDown(): void
    {
        if (isset($this->db, $this->userId)) {
            $this->db->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);
        }
    }

    /** A successful response must expire the cookie at its original path without a response body. */
    private function assertCleared(ServerRequestInterface $request): void
    {
        $response = $this->app->handle($request);
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertTrue($response->getHeader('Set-Cookie') === [
            'library_refresh_token=; Path=/api/auth; Max-Age=0; HttpOnly; SameSite=Lax; Secure',
        ]);
    }

    /** Only the identified browser session should end, even on repeated logout. */
    public function testCookieLogout(): void
    {
        $current = $this->sessions->start($this->userId);
        $other = $this->sessions->start($this->userId);
        $request = $this->request->withCookieParams(['library_refresh_token' => $current->refresh()]);
        $this->assertCleared($request);
        self::assertNull($this->sessions->userIdForAccess($current->access()));
        self::assertNull($this->sessions->refresh($current->refresh()));
        $this->assertCleared($request);
        $this->assertCleared($this->request);
        self::assertSame($this->userId, $this->sessions->userIdForAccess($other->access()));
    }

    /** Logout may arrive with the old cookie after a refresh committed but its response was lost. */
    public function testLogoutAfterLostRefreshResponse(): void
    {
        $old = $this->sessions->start($this->userId);
        $other = $this->sessions->start($this->userId);
        $new = $this->sessions->refresh($old->refresh());
        self::assertNotNull($new);
        self::assertSame($this->userId, $this->sessions->userIdForAccess($new->access()));

        $this->assertCleared($this->request->withCookieParams(['library_refresh_token' => $old->refresh()]));
        self::assertNull($this->sessions->userIdForAccess($new->access()));
        self::assertNull($this->sessions->refresh($new->refresh()));
        self::assertSame($this->userId, $this->sessions->userIdForAccess($other->access()));
    }

    /** An unusable but present cookie must not switch the target to a different Bearer session. */
    public function testBearerFallbackRequiresMissingCookie(): void
    {
        $pair = $this->sessions->start($this->userId);
        $request = $this->request->withHeader('Authorization', 'Bearer ' . $pair->access());
        foreach (['', [], bin2hex(random_bytes(32))] as $cookie) {
            $this->assertCleared($request->withCookieParams(['library_refresh_token' => $cookie]));
            self::assertSame($this->userId, $this->sessions->userIdForAccess($pair->access()));
        }
        $this->assertCleared($request);
        self::assertNull($this->sessions->refresh($pair->refresh()));
    }

    /** CSRF failure must take precedence over a conflict and neither error may change session state. */
    public function testCsrfAndConflict(): void
    {
        $first = $this->sessions->start($this->userId);
        $second = $this->sessions->start($this->userId);
        $request = $this->request->withCookieParams(['library_refresh_token' => $first->refresh()])
            ->withHeader('Authorization', 'Bearer ' . $second->access());
        foreach ([
            [$request->withoutHeader('X-CSRF-Protection'), 403, 'CSRF_FAILED'],
            [$request->withHeader('Origin', 'https://other.test'), 403, 'CSRF_FAILED'],
            [$request, 409, 'AUTH_SESSION_CONFLICT'],
        ] as [$attempt, $status, $code]) {
            $response = $this->app->handle($attempt);
            self::assertSame($status, $response->getStatusCode());
            self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
            self::assertFalse($response->hasHeader('Set-Cookie'));
            $problem = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($code, $problem['code']);
            self::assertSame($response->getHeaderLine('X-Request-ID'), $problem['requestId']);
            self::assertSame($this->userId, $this->sessions->userIdForAccess($first->access()));
            self::assertSame($this->userId, $this->sessions->userIdForAccess($second->access()));
        }
        $this->assertCleared($request->withHeader('Authorization', 'Bearer ' . $first->access()));
        self::assertNull($this->sessions->userIdForAccess($first->access()));
        self::assertSame($this->userId, $this->sessions->userIdForAccess($second->access()));
    }
}
