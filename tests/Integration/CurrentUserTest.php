<?php
declare(strict_types=1);

namespace Library\Tests\Integration;

use Library\Auth\SessionService;
use Library\Auth\TokenPair;
use Library\Bootstrap\ApplicationFactory;
use Library\Configuration\Options\CorsOptions;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\TestConfiguration;
use Library\Users\AdminRepository;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Ramsey\Uuid\Uuid;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Exercise the Bearer middleware and profile endpoint with committed MariaDB sessions. */
final class CurrentUserTest extends TestCase
{
    private App $app;
    private PDO $db;
    private string $id;
    private TokenPair $pair;
    private ServerRequestInterface $request;

    /** Send a trusted origin to verify CORS on both success and authentication failure. */
    protected function setUp(): void
    {
        $cors = new CorsOptions(true, ['https://library.test'], ['GET'], ['Authorization'], [], true, 600);
        $config = TestConfiguration::create(cors: $cors, database: IntegrationDatabase::options());
        $this->app = ApplicationFactory::fromConfiguration($config);
        $container = $this->app->getContainer();
        $this->db = $container->get(PDO::class);
        $this->id = Uuid::uuid7()->toString();
        $container->get(AdminRepository::class)->insertUser($this->id, 'me-test', 'Jiří', 'Novák');
        $this->pair = $container->get(SessionService::class)->start($this->id);
        $this->request = (new ServerRequestFactory())->createServerRequest('GET', '/api/auth/me')
            ->withHeader('Origin', 'https://library.test');
    }

    /** Cascade removal of the test user to the session and refresh history. */
    protected function tearDown(): void
    {
        if (isset($this->db, $this->id)) {
            $this->db->prepare('DELETE FROM users WHERE id = ?')->execute([$this->id]);
        }
    }

    /** Only the verified identity determines the four public fields. */
    public function testProfile(): void
    {
        $request = $this->request->withHeader('Authorization', 'bearer ' . $this->pair->access())
            ->withQueryParams(['id' => Uuid::uuid7()->toString()]);
        $response = $this->app->handle($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('https://library.test', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertSame([
            'id' => $this->id,
            'username' => 'me-test',
            'givenNames' => 'Jiří',
            'familyName' => 'Novák',
        ], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));
    }

    /** Refresh cookies and ambiguous or unsupported headers cannot authorize a request. */
    public function testInvalidCredentials(): void
    {
        $auth = 'Bearer ' . $this->pair->access();
        $this->assertUnauthorized($this->request);
        $this->assertUnauthorized($this->request->withCookieParams(['library_refresh_token' => $this->pair->refresh()]));
        foreach (['Basic invalid', 'Bearer short', "$auth extra", [$auth, $auth]] as $header) {
            $this->assertUnauthorized($this->request->withHeader('Authorization', $header));
        }
        $this->assertUnauthorized($this->request->withHeader('Authorization', 'Bearer ' . $this->pair->refresh()), true);
    }

    /** The same HTTP request must stop working immediately at expiry or revocation. */
    public function testSessionChanges(): void
    {
        $request = $this->request->withHeader('Authorization', 'Bearer ' . $this->pair->access());
        self::assertSame(200, $this->app->handle($request)->getStatusCode());
        $this->db->prepare('UPDATE auth_sessions SET access_token_expires_at = UTC_TIMESTAMP(6) WHERE user_id = ?')
            ->execute([$this->id]);
        $this->assertUnauthorized($request, true);

        $sessions = $this->app->getContainer()->get(SessionService::class);
        $pair = $sessions->refresh($this->pair->refresh());
        self::assertNotNull($pair);
        $request = $request->withHeader('Authorization', 'Bearer ' . $pair->access());
        self::assertSame(200, $this->app->handle($request)->getStatusCode());
        $sessions->logout($pair->refresh());
        $this->assertUnauthorized($request, true);
    }

    /** A rejection must retain the challenge, CORS, request ID and cache policy. */
    private function assertUnauthorized(ServerRequestInterface $request, bool $invalidToken = false): void
    {
        $response = $this->app->handle($request);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('https://library.test', $response->getHeaderLine('Access-Control-Allow-Origin'));
        $challenge = 'Bearer realm="library"' . ($invalidToken ? ', error="invalid_token"' : '');
        self::assertSame($challenge, $response->getHeaderLine('WWW-Authenticate'));
        $problem = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('UNAUTHORIZED', $problem['code']);
        self::assertSame($response->getHeaderLine('X-Request-ID'), $problem['requestId']);
    }
}
