<?php
declare(strict_types=1);

namespace Library\Tests\Integration;

use Library\Auth\SessionService;
use Library\Auth\TokenPair;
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

/** Check refresh transport and its effects on the persisted session through Slim. */
final class RefreshTest extends TestCase
{
    private App $app;
    private PDO $db;
    private SessionService $sessions;
    private string $userId;
    private TokenPair $pair;
    private ServerRequestInterface $request;

    /** Each test starts with one active session and a trusted browser origin. */
    protected function setUp(): void
    {
        $config = TestConfiguration::create(database: IntegrationDatabase::options());
        $this->app = ApplicationFactory::fromConfiguration($config);
        $container = $this->app->getContainer();
        $this->db = $container->get(PDO::class);
        $this->userId = Uuid::uuid7()->toString();
        $container->get(AdminRepository::class)->insertUser($this->userId, 'refresh-test', 'Test', 'User');
        $this->sessions = $container->get(SessionService::class);
        $this->pair = $this->sessions->start($this->userId);
        $this->request = (new ServerRequestFactory())->createServerRequest('POST', '/api/auth/refresh')
            ->withHeader('Origin', 'https://library.test')
            ->withHeader('X-CSRF-Protection', '1')
            ->withCookieParams(['library_refresh_token' => $this->pair->refresh()]);
    }

    /** Delete only the fixture user and its cascaded session history. */
    protected function tearDown(): void
    {
        if (isset($this->db, $this->userId)) {
            $this->db->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);
        }
    }

    /** Failures must never overwrite a newer browser cookie or issue a Bearer challenge. */
    private function assertRejected(ServerRequestInterface $request, int $status = 401): void
    {
        $response = $this->app->handle($request);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertFalse($response->hasHeader('WWW-Authenticate'));
        $problem = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($status === 401 ? 'UNAUTHORIZED' : 'CSRF_FAILED', $problem['code']);
        self::assertSame($response->getHeaderLine('X-Request-ID'), $problem['requestId']);
    }

    /** Rotation near the deadline must cap both lifetimes. Replay revokes the new pair too. */
    public function testRotationAndReplay(): void
    {
        $this->db->prepare('UPDATE auth_sessions SET expires_at = UTC_TIMESTAMP(6) + INTERVAL 60 SECOND WHERE user_id = ?')
            ->execute([$this->userId]);
        $response = $this->app->handle($this->request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['accessToken', 'expiresIn'], array_keys($data));
        self::assertTrue($data['expiresIn'] > 0 && $data['expiresIn'] <= 60);
        $cookie = $response->getHeaderLine('Set-Cookie');
        self::assertTrue(preg_match('/^library_refresh_token=([a-f0-9]{64}); Path=\/api\/auth; Max-Age=(\d+); HttpOnly; SameSite=Lax; Secure$/D', $cookie, $parts) === 1);
        self::assertTrue((int) $parts[2] > 0 && (int) $parts[2] <= 60);
        self::assertTrue($parts[1] !== $this->pair->refresh());
        self::assertNull($this->sessions->userIdForAccess($this->pair->access()));
        self::assertSame($this->userId, $this->sessions->userIdForAccess($data['accessToken']));

        $this->assertRejected($this->request);
        self::assertNull($this->sessions->userIdForAccess($data['accessToken']));
        $this->assertRejected($this->request->withCookieParams(['library_refresh_token' => $parts[1]]));
    }

    /** Reject missing, malformed, unknown and misplaced credentials without touching the valid session. */
    public function testCookieOnly(): void
    {
        $missing = $this->request->withCookieParams([])->withHeader('Authorization', 'Bearer ' . $this->pair->access());
        $missing->getBody()->write(json_encode(['refreshToken' => $this->pair->refresh()], JSON_THROW_ON_ERROR));
        $this->assertRejected($missing);
        foreach (['short', [], bin2hex(random_bytes(32)), $this->pair->access()] as $invalid) {
            $this->assertRejected($this->request->withCookieParams(['library_refresh_token' => $invalid]));
        }
        self::assertSame(200, $this->app->handle($this->request)->getStatusCode());
    }

    /** Rejected cross-site requests must leave the cookie usable for the legitimate client. */
    public function testCsrfBeforeRotation(): void
    {
        $this->assertRejected($this->request->withoutHeader('X-CSRF-Protection'), 403);
        $this->assertRejected($this->request->withHeader('Origin', 'https://other.test'), 403);
        self::assertSame(200, $this->app->handle($this->request)->getStatusCode());
    }

    /** An expired access token permits refresh, but an expired session does not. */
    public function testSessionExpiry(): void
    {
        $this->db->prepare('UPDATE auth_sessions SET expires_at = UTC_TIMESTAMP(6) WHERE user_id = ?')
            ->execute([$this->userId]);
        $this->assertRejected($this->request);
    }
}
